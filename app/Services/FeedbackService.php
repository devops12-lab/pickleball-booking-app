<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\Feedback;
use App\Models\FeedbackAttachment;
use App\Models\FeedbackNote;
use App\Models\FeedbackStatusChange;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Mail\AccountEmails;
use App\Support\Compat\AdminView;
use App\Support\Compat\NotificationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Private feedback: saving it with its screenshots, moving it through the
 * workflow, and telling the right people. Notices go out after the change is
 * saved, so a failed save never sends one.
 */
class FeedbackService
{
    /** An Admin with an unread new-feedback notice this recent gets no second one. */
    private const ADMIN_NOTICE_QUIET_MINUTES = 10;

    /** Screenshots keep enough detail to read text on them. */
    private const SCREENSHOT_MAX_SIDE = 2000;

    public function __construct(private FeedImageStore $images) {}

    /**
     * The roles feedback can be sent as. A person can hold several; the
     * first one is used when they don't pick.
     *
     * @return list<string>
     */
    public static function rolesOf(User $user): array
    {
        $roles = TenantUser::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->whereHas('tenant', fn ($q) => $q->where('slug', '!=', 'platform-admin'))
            ->with('role')
            ->get()
            ->map(fn (TenantUser $row): ?string => $row->role?->name)
            ->filter(fn (?string $role): bool => in_array($role, ['owner', 'staff', 'organizer'], true))
            ->values()
            ->all();

        if ($user->organizer_status === 'approved') {
            $roles[] = 'organizer';
        }

        if ($user->playerProfile()->exists()) {
            $roles[] = 'player';
        }

        return array_values(array_intersect(Feedback::ROLES, $roles));
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<UploadedFile>  $screenshots
     */
    public function submit(User $user, array $values, array $screenshots): Feedback
    {
        $stored = [];

        try {
            foreach ($screenshots as $screenshot) {
                $stored[] = $this->images->store($screenshot, FeedbackAttachment::DIRECTORY, FeedbackAttachment::DISK, self::SCREENSHOT_MAX_SIDE);
            }

            $feedback = DB::transaction(function () use ($user, $values, $stored): Feedback {
                $feedback = Feedback::query()->create([...$values, 'user_id' => $user->id, 'status' => 'new', 'priority' => 'normal']);

                foreach ($stored as $image) {
                    $feedback->attachments()->create($image);
                }

                FeedbackStatusChange::query()->create([
                    'feedback_id' => $feedback->id,
                    'user_id' => $user->id,
                    'from_status' => null,
                    'to_status' => 'new',
                ]);

                return $feedback;
            });
        } catch (Throwable $exception) {
            foreach ($stored as $image) {
                $this->images->delete($image['path'], FeedbackAttachment::DISK);
            }

            throw $exception;
        }

        NotificationService::notifyOnce(
            "feedback.received:{$feedback->id}",
            (int) $user->id,
            'platform',
            'feedback.received',
            'We received your feedback',
            'Thanks for telling us about "'.Str::limit($feedback->subject, 80).'". You can follow it under Feedback.',
            '/feedback',
        );
        $this->tellAdmins($feedback, $user);
        app(AccountEmails::class)->feedbackReceived($feedback->loadMissing('user'));

        return $feedback;
    }

    /**
     * Change status, priority, assignee or archiving. Every status step is
     * kept, and the submitter hears when it is resolved.
     *
     * @param  array<string, mixed>  $changes
     */
    public function update(Feedback $feedback, User $admin, array $changes): Feedback
    {
        $resolvedNow = false;

        DB::transaction(function () use ($feedback, $admin, $changes, &$resolvedNow): void {
            $row = Feedback::query()->lockForUpdate()->findOrFail($feedback->id);
            $values = [];
            $summary = [];

            if (isset($changes['status']) && $changes['status'] !== $row->status) {
                FeedbackStatusChange::query()->create([
                    'feedback_id' => $row->id,
                    'user_id' => $admin->id,
                    'from_status' => $row->status,
                    'to_status' => $changes['status'],
                ]);
                $values['status'] = $changes['status'];
                $summary[] = 'status '.str_replace('_', ' ', $row->status).' → '.str_replace('_', ' ', $changes['status']);

                if ($changes['status'] === 'resolved') {
                    $values['resolved_by'] = $admin->id;
                    $values['resolved_at'] = now();
                    $resolvedNow = true;
                }
            }

            if (isset($changes['priority']) && $changes['priority'] !== $row->priority) {
                $values['priority'] = $changes['priority'];
                $summary[] = "priority {$row->priority} → {$changes['priority']}";
            }

            if (array_key_exists('assigned_to', $changes) && (int) $changes['assigned_to'] !== (int) $row->assigned_to) {
                $values['assigned_to'] = $changes['assigned_to'];
                $summary[] = $changes['assigned_to'] === null ? 'unassigned' : 'assigned to '.User::query()->whereKey($changes['assigned_to'])->value('name');
            }

            if (array_key_exists('archived', $changes) && (bool) $changes['archived'] !== ($row->archived_at !== null)) {
                $values['archived_at'] = $changes['archived'] ? now() : null;
                $summary[] = $changes['archived'] ? 'archived' : 'taken out of the archive';
            }

            if ($values === []) {
                return;
            }

            $row->update($values);
            AdminView::writeAudit(
                action: 'feedback.updated',
                summary: 'Feedback #'.$row->id.': '.implode(', ', $summary),
                type: 'feedback',
                id: (int) $row->id,
                name: Str::limit((string) $row->subject, 120),
                reason: null,
            );
        });

        $feedback->refresh();

        if ($resolvedNow && $feedback->user_id !== null) {
            NotificationService::notifyOnce(
                "feedback.resolved:{$feedback->id}",
                (int) $feedback->user_id,
                'platform',
                'feedback.resolved',
                'Your feedback was resolved',
                'CourtFlex resolved "'.Str::limit($feedback->subject, 80).'". Thank you for helping us improve.',
                '/feedback',
            );
            app(AccountEmails::class)->feedbackResolved($feedback->loadMissing('user'));
        }

        return $feedback;
    }

    public function addNote(Feedback $feedback, User $admin, string $body): FeedbackNote
    {
        return DB::transaction(function () use ($feedback, $admin, $body): FeedbackNote {
            $note = FeedbackNote::query()->create(['feedback_id' => $feedback->id, 'user_id' => $admin->id, 'body' => $body]);
            AdminView::writeAudit(
                action: 'feedback.note_added',
                summary: 'Added a note to feedback #'.$feedback->id,
                type: 'feedback',
                id: (int) $feedback->id,
                name: Str::limit((string) $feedback->subject, 120),
                reason: null,
            );

            return $note;
        });
    }

    /**
     * One notice per Admin per burst: someone who already has an unread
     * new-feedback notice from the last few minutes finds the rest in the inbox.
     */
    private function tellAdmins(Feedback $feedback, User $from): void
    {
        foreach (NotificationService::systemAdmins((int) $from->id) as $adminId) {
            $recent = AppNotification::query()
                ->where('user_id', $adminId)
                ->where('type', 'feedback.new')
                ->whereNull('read_at')
                ->where('created_at', '>', now()->subMinutes(self::ADMIN_NOTICE_QUIET_MINUTES))
                ->exists();

            if ($recent) {
                continue;
            }

            NotificationService::notifyOnce(
                "feedback.new:{$feedback->id}",
                $adminId,
                'platform',
                'feedback.new',
                'New feedback',
                ucfirst($feedback->submitter_role).' feedback: "'.Str::limit($feedback->subject, 80).'"',
                '/feedback/'.$feedback->id,
            );
        }
    }
}
