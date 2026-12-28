<?php

namespace App\Support\Compat;

use App\Models\Feedback;
use App\Models\FeedbackAttachment;
use App\Models\FeedbackNote;
use App\Models\FeedbackStatusChange;

/**
 * Feedback as the submitter sees it, and as Admins see it. The submitter's
 * version never carries notes, priority, assignee or who changed what.
 */
class FeedbackView
{
    /**
     * @return array<string, mixed>
     */
    public static function mine(Feedback $feedback): array
    {
        $feedback->loadMissing(['attachments', 'statusChanges']);

        return [
            'id' => (string) $feedback->id,
            'category' => (string) $feedback->category,
            'subject' => (string) $feedback->subject,
            'message' => (string) $feedback->message,
            'rating' => $feedback->rating,
            'status' => (string) $feedback->status,
            'submitted_at' => $feedback->created_at?->toIso8601String(),
            'resolved_at' => $feedback->resolved_at?->toIso8601String(),
            'attachments' => $feedback->attachments->map(fn (FeedbackAttachment $file): array => self::attachment($file))->all(),
            'history' => $feedback->statusChanges->map(fn (FeedbackStatusChange $change): array => [
                'status' => (string) $change->to_status,
                'at' => $change->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * A row in the Admin inbox.
     *
     * @return array<string, mixed>
     */
    public static function row(Feedback $feedback): array
    {
        return [
            'id' => (string) $feedback->id,
            'category' => (string) $feedback->category,
            'subject' => (string) $feedback->subject,
            'excerpt' => mb_strimwidth((string) $feedback->message, 0, 160, '…'),
            'rating' => $feedback->rating,
            'status' => (string) $feedback->status,
            'priority' => (string) $feedback->priority,
            'submitter' => $feedback->user === null ? null : [
                'id' => (string) $feedback->user->id,
                'name' => (string) $feedback->user->name,
                'email' => (string) $feedback->user->email,
            ],
            'submitter_role' => (string) $feedback->submitter_role,
            'assignee' => $feedback->assignee === null ? null : ['id' => (string) $feedback->assignee->id, 'name' => (string) $feedback->assignee->name],
            'attachments_count' => (int) ($feedback->attachments_count ?? $feedback->attachments()->count()),
            'archived' => $feedback->archived_at !== null,
            'submitted_at' => $feedback->created_at?->toIso8601String(),
            'updated_at' => $feedback->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function detail(Feedback $feedback): array
    {
        $feedback->loadMissing(['user', 'assignee', 'resolver', 'attachments', 'notes.author', 'statusChanges.author']);
        $feedback->loadCount('attachments');

        return self::row($feedback) + [
            'message' => (string) $feedback->message,
            'app_version' => $feedback->app_version,
            'platform' => $feedback->platform,
            'module_reference' => $feedback->module_reference,
            'resolved_by' => $feedback->resolver === null ? null : ['id' => (string) $feedback->resolver->id, 'name' => (string) $feedback->resolver->name],
            'resolved_at' => $feedback->resolved_at?->toIso8601String(),
            'attachments' => $feedback->attachments->map(fn (FeedbackAttachment $file): array => self::attachment($file))->all(),
            'notes' => $feedback->notes->map(fn (FeedbackNote $note): array => [
                'id' => (string) $note->id,
                'body' => (string) $note->body,
                'by' => (string) ($note->author?->name ?? 'Former admin'),
                'at' => $note->created_at?->toIso8601String(),
            ])->all(),
            'history' => $feedback->statusChanges->map(fn (FeedbackStatusChange $change): array => [
                'from' => $change->from_status,
                'to' => (string) $change->to_status,
                'by' => (string) ($change->author?->name ?? 'System'),
                'at' => $change->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * Opened through the API, which checks who is asking; the file has no public address.
     *
     * @return array<string, mixed>
     */
    private static function attachment(FeedbackAttachment $file): array
    {
        return [
            'id' => (string) $file->id,
            'url' => '/api/v1/feedback/attachments/'.$file->id,
            'mime' => (string) $file->mime,
            'width' => $file->width,
            'height' => $file->height,
        ];
    }
}
