<?php

namespace App\Services\Legal;

use App\Models\LegalAcceptance;
use App\Models\LegalDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Reading published legal documents and recording who agreed to what.
 * Acceptances are insert-only history; a new version means new rows.
 */
class LegalService
{
    public function __construct(private readonly HtmlSanitizer $sanitizer) {}

    /**
     * The published document for a type, or null when none has been published.
     */
    public function published(string $type): ?LegalDocument
    {
        return LegalDocument::published($type);
    }

    /**
     * The versions a user accepted most recently for each type.
     *
     * @return array<string, LegalDocument>
     */
    public function acceptedBy(User $user): array
    {
        $rows = LegalAcceptance::query()
            ->with('document')
            ->where('user_id', $user->id)
            ->whereHas('document', fn ($query) => $query->where('status', 'published'))
            ->orderByDesc('accepted_at')
            ->get();

        $accepted = [];

        foreach ($rows as $row) {
            $type = $row->document?->type;

            if ($type !== null && ! isset($accepted[$type])) {
                $accepted[$type] = $row->document;
            }
        }

        return $accepted;
    }

    /**
     * Record agreement to the currently published versions. Called at
     * registration (context: registration) and on material changes
     * (context: reacceptance). Missing published documents are skipped so a
     * fresh install never blocks sign-up.
     *
     * @param  list<string>  $types
     */
    public function recordAcceptance(User $user, string $context, array $types = LegalDocument::TYPES): void
    {
        $documents = [];

        foreach ($types as $type) {
            $document = LegalDocument::published($type);

            if ($document !== null) {
                $documents[$document->id] = $document;
            }
        }

        if ($documents === []) {
            return;
        }

        DB::transaction(function () use ($user, $context, $documents): void {
            foreach ($documents as $document) {
                // One row per user per document: retries and re-reading /me
                // never duplicate the record.
                LegalAcceptance::query()->firstOrCreate(
                    ['user_id' => $user->id, 'document_id' => $document->id],
                    ['context' => $context, 'accepted_at' => now()],
                );
            }
        });
    }

    /**
     * Publish a draft: immutable from here on, with its effective date.
     */
    public function publish(LegalDocument $document, ?string $effectiveAt): LegalDocument
    {
        $document->forceFill([
            'status' => 'published',
            'effective_at' => $effectiveAt ? now()->parse($effectiveAt)->toDateString() : now()->toDateString(),
            'published_at' => now(),
        ])->save();

        return $document->refresh();
    }

    public function sanitize(string $html): string
    {
        return $this->sanitizer->clean($html);
    }
}
