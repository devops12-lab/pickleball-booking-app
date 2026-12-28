<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Api\V1\Compat\Concerns\AuthorizesPlatformAdmin;
use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Advertisement;
use App\Models\FeedPost;
use App\Models\User;
use App\Services\FeedService;
use App\Services\FileUploadService;
use App\Support\Compat\AdminView;
use App\Support\Compat\AdvertisementView;
use App\Support\FeedAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Paid banners on the player home carousel and interactive posts in the
 * Community Feed. Admins and System Admins configure the photo, copy, sponsor
 * tags, and link; everyone sees what is showing, posted as CourtFlex Official.
 */
class AdvertisementController extends Controller
{
    use ApiResponse, AuthorizesPlatformAdmin;

    /** The home carousel gets a handful of slots, never the whole backlog. */
    private const CAROUSEL_LIMIT = 10;

    private const IMAGE_DIRECTORY = 'advertisements';

    private const STATUS_RANK = ['live' => 0, 'scheduled' => 1, 'paused' => 2, 'ended' => 3];

    /** @var list<string> */
    private const ADMIN_WITH = [
        'feedPost.tags.user.playerProfile',
        'feedPost.tags.user.tenantUsers.role',
        'feedPost.tags.user.tenantUsers.tenant',
    ];

    public function __construct(private FeedService $feed) {}

    public function index(): JsonResponse
    {
        $rows = Advertisement::query()
            ->showing()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit(self::CAROUSEL_LIMIT)
            ->get()
            ->map(fn (Advertisement $advertisement): array => AdvertisementView::banner($advertisement))
            ->all();

        return $this->successResponse(data: $rows);
    }

    public function adminIndex(): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformStaff()) {
            return $denied;
        }

        $now = CarbonImmutable::now();

        $rows = Advertisement::query()
            ->with(self::ADMIN_WITH)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->sort(function (Advertisement $a, Advertisement $b) use ($now): int {
                return self::STATUS_RANK[AdvertisementView::status($a, $now)]
                    <=> self::STATUS_RANK[AdvertisementView::status($b, $now)]
                    ?: $a->sort_order <=> $b->sort_order
                    ?: $a->id <=> $b->id;
            })
            ->values();

        $clubs = FeedAccess::clubsByCreator(
            $rows->flatMap(fn (Advertisement $ad) => $ad->feedPost?->tags->pluck('user_id') ?? collect())->unique()->values()->all(),
        );

        return $this->successResponse(
            data: $rows->map(fn (Advertisement $advertisement): array => AdvertisementView::advertisement($advertisement, $clubs))->all(),
        );
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformStaff()) {
            return $denied;
        }

        $input = $this->advertisementInput($request, requireImage: true);

        if ($input['errors'] !== []) {
            return $this->validationError($input['errors']);
        }

        $values = $input['values'];
        /** @var User $actor */
        $actor = $request->user();
        $advertisement = new Advertisement([
            'title' => $values['title'],
            'tagline' => $values['tagline'],
            'body' => $values['body'],
            'advertiser' => $values['advertiser'],
            'link_url' => $values['link_url'],
            'cta_label' => $values['cta_label'],
            'is_active' => $values['is_active'],
            'sort_order' => $values['sort_order'],
            'starts_at' => $values['starts_at'],
            'ends_at' => $values['ends_at'],
            'created_by' => $actor->id,
        ]);

        $advertisement->image_path = $this->storeImage($request, $values['image_url']);
        $advertisement->save();

        $this->syncFeedPost($advertisement, $actor, $values['tags'] ?? []);

        AdminView::writeAudit(
            action: 'advertisement.created',
            summary: 'Added "'.$advertisement->title.'" to the home carousel and community feed'
                .($advertisement->advertiser !== null ? ' for '.$advertisement->advertiser : ''),
            type: 'advertisement',
            id: (int) $advertisement->id,
            name: (string) $advertisement->title,
            reason: null,
        );

        return $this->successResponse(
            data: AdvertisementView::advertisement($advertisement->fresh(self::ADMIN_WITH)),
            message: 'Advertisement added.',
            code: Response::HTTP_CREATED,
        );
    }

    public function update(Request $request, string $advertisement): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformStaff()) {
            return $denied;
        }

        $row = Advertisement::query()->with(self::ADMIN_WITH)->find($advertisement);

        if ($row === null) {
            return $this->errorResponse("This advertisement doesn't exist.", code: Response::HTTP_NOT_FOUND);
        }

        $input = $this->advertisementInput($request, advertisement: $row);

        if ($input['errors'] !== []) {
            return $this->validationError($input['errors']);
        }

        $values = $input['values'];

        if ($request->hasFile('image') || $values['image_url'] !== null) {
            $this->deleteStoredImage($row);
            $row->image_path = $this->storeImage($request, $values['image_url']);
        }

        $row->fill([
            'title' => $values['title'],
            'tagline' => $values['tagline'],
            'body' => $values['body'],
            'advertiser' => $values['advertiser'],
            'link_url' => $values['link_url'],
            'cta_label' => $values['cta_label'],
            'is_active' => $values['is_active'],
            'sort_order' => $values['sort_order'],
            'starts_at' => $values['starts_at'],
            'ends_at' => $values['ends_at'],
        ]);
        $row->save();

        /** @var User $actor */
        $actor = $request->user();
        $this->syncFeedPost($row, $actor, $values['tags']);

        AdminView::writeAudit(
            action: 'advertisement.updated',
            summary: 'Edited "'.$row->title.'" on the home carousel and community feed',
            type: 'advertisement',
            id: (int) $row->id,
            name: (string) $row->title,
            reason: null,
        );

        return $this->successResponse(
            data: AdvertisementView::advertisement($row->fresh(self::ADMIN_WITH)),
            message: 'Advertisement saved.',
        );
    }

    public function destroy(string $advertisement): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformStaff()) {
            return $denied;
        }

        $row = Advertisement::query()->with('feedPost')->find($advertisement);

        if ($row === null) {
            return $this->errorResponse("This advertisement doesn't exist.", code: Response::HTTP_NOT_FOUND);
        }

        $this->deleteStoredImage($row);
        $name = (string) $row->title;
        $id = (int) $row->id;
        $feedPost = $row->feedPost;
        $row->delete();

        if ($feedPost !== null) {
            $this->feed->deletePost($feedPost);
        }

        AdminView::writeAudit(
            action: 'advertisement.deleted',
            summary: 'Removed "'.$name.'" from the home carousel and community feed',
            type: 'advertisement',
            id: $id,
            name: $name,
            reason: null,
        );

        return $this->successResponse(data: ['id' => (string) $id], message: 'Advertisement removed.');
    }

    /**
     * @return array{errors: array<string, array<int, string>>, values: array<string, mixed>}
     */
    private function advertisementInput(
        Request $request,
        bool $requireImage = false,
        ?Advertisement $advertisement = null,
    ): array {
        $errors = [];

        $title = trim((string) $request->input('title', $advertisement?->title ?? ''));
        if ($title === '' || mb_strlen($title) > 80) {
            $errors['title'] = ['Give the banner a headline of up to 80 characters.'];
        }

        $tagline = $request->has('tagline')
            ? $this->nullableString($request->input('tagline'))
            : $advertisement?->tagline;
        if ($tagline !== null && mb_strlen($tagline) > 160) {
            $errors['tagline'] = ['Keep the supporting line under 160 characters.'];
        }

        $body = $request->has('body')
            ? $this->nullableMultilineString($request->input('body'))
            : $advertisement?->body;
        if ($body !== null && mb_strlen($body) > 2000) {
            $errors['body'] = ['Keep the post message under 2,000 characters.'];
        }

        $advertiser = $request->has('advertiser')
            ? $this->nullableString($request->input('advertiser'))
            : $advertisement?->advertiser;
        if ($advertiser !== null && mb_strlen($advertiser) > 80) {
            $errors['advertiser'] = ['Keep the advertiser name under 80 characters.'];
        }

        $tags = null;
        if ($request->has('tags') || $request->boolean('tags_cleared')) {
            $rawTags = $request->boolean('tags_cleared') ? [] : $request->input('tags', []);

            if (! is_array($rawTags)) {
                $errors['tags'] = ['Choose valid sponsors to tag.'];
            } else {
                $ids = [];
                $invalid = false;

                foreach ($rawTags as $rawId) {
                    if (is_int($rawId) || (is_string($rawId) && ctype_digit($rawId))) {
                        $ids[] = (int) $rawId;
                    } else {
                        $invalid = true;
                    }
                }

                $ids = array_values(array_unique($ids));

                if ($invalid) {
                    $errors['tags'] = ['Choose valid sponsors to tag.'];
                } elseif (count($ids) > FeedAccess::MAX_TAGS) {
                    $errors['tags'] = ['Tag up to '.FeedAccess::MAX_TAGS.' sponsors.'];
                } elseif ($ids !== [] && FeedAccess::taggable()->whereIn('id', $ids)->count() !== count($ids)) {
                    $errors['tags'] = ['Tag players, venue owners and organizers with an active account.'];
                } else {
                    $tags = $ids;
                }
            }
        }

        $ctaLabel = $this->nullableString($request->input('cta_label')) ?? 'Learn more';
        if (mb_strlen($ctaLabel) > 40) {
            $errors['cta_label'] = ['Keep the button label under 40 characters.'];
        }

        $linkUrl = $this->nullableString($request->input('link_url'));
        if ($linkUrl !== null && ! $this->isAllowedLink($linkUrl)) {
            $errors['link_url'] = ['Use a full https:// link, or a page on CourtFlex like /venues/my-club.'];
        }

        $imageUrl = $this->nullableString($request->input('image_url'));
        if ($imageUrl !== null && ! $this->isAllowedLink($imageUrl)) {
            $errors['image_url'] = ['Use a full https:// image link.'];
        }

        if ($request->hasFile('image')) {
            $imageValidator = Validator::make(
                ['image' => $request->file('image')],
                ['image' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:10240']],
                [
                    'image.image' => 'Upload a valid JPG, PNG or WebP photo.',
                    'image.mimes' => 'Upload a JPG, PNG or WebP photo.',
                    'image.max' => 'Keep the photo under 10 MB.',
                ],
            );

            if ($imageValidator->fails()) {
                $errors['image'] = $imageValidator->errors()->get('image');
            }
        } elseif ($requireImage && $imageUrl === null) {
            $errors['image'] = ['Add the banner photo.'];
        }

        $isActive = $advertisement?->is_active ?? true;
        if ($request->has('is_active')) {
            $raw = $request->input('is_active');
            $parsed = is_bool($raw) ? $raw : filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($parsed === null) {
                $errors['is_active'] = ['Choose showing or paused.'];
            } else {
                $isActive = $parsed;
            }
        }

        $sortOrder = $advertisement?->sort_order ?? 0;
        if ($request->has('sort_order') && $request->input('sort_order') !== '' && $request->input('sort_order') !== null) {
            $raw = $request->input('sort_order');
            $integer = is_numeric($raw) && (float) $raw === floor((float) $raw) ? (int) $raw : null;

            if ($integer === null || $integer < 0 || $integer > 99) {
                $errors['sort_order'] = ['Use a whole number from 0 to 99.'];
            } else {
                $sortOrder = $integer;
            }
        }

        $startsAt = $advertisement?->starts_at ?? CarbonImmutable::now();
        if ($request->filled('starts_at')) {
            $parsed = $this->parseMoment((string) $request->input('starts_at'));

            if ($parsed === null) {
                $errors['starts_at'] = ['Pick a valid start time.'];
            } else {
                $startsAt = $parsed;
            }
        }

        $endsAt = $advertisement?->ends_at;
        if ($request->has('ends_at')) {
            $raw = $this->nullableString($request->input('ends_at'));

            if ($raw === null) {
                $endsAt = null;
            } else {
                $parsed = $this->parseMoment($raw);

                if ($parsed === null) {
                    $errors['ends_at'] = ['Pick a valid end time.'];
                } else {
                    $endsAt = $parsed;
                }
            }
        }

        if ($endsAt !== null && $endsAt->lessThanOrEqualTo($startsAt)) {
            $errors['ends_at'] = ['The end time has to come after the start.'];
        }

        return [
            'errors' => $errors,
            'values' => [
                'title' => $title,
                'tagline' => $tagline,
                'body' => $body,
                'advertiser' => $advertiser,
                'link_url' => $linkUrl,
                'cta_label' => $ctaLabel,
                'is_active' => $isActive,
                'sort_order' => $sortOrder,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'image_url' => $imageUrl,
                'tags' => $tags,
            ],
        ];
    }

    /**
     * Keep a 1-to-1 CourtFlex Official FeedPost synced with this advertisement
     * so players, owners, staff, and organizers can react, comment, and share,
     * and tagged sponsors receive notifications when the advertisement is live.
     *
     * @param  list<int>|null  $tagIds  Null leaves existing tags untouched.
     */
    private function syncFeedPost(Advertisement $advertisement, User $actor, ?array $tagIds): FeedPost
    {
        $postBody = $advertisement->body ?: ($advertisement->tagline ?: $advertisement->title);
        $attributes = [
            'author_type' => 'platform',
            'author_id' => 0,
            'category' => 'advertisement',
            'title' => $advertisement->title,
            'body' => $postBody,
            'visibility' => 'public',
            'status' => $advertisement->is_active ? 'published' : 'archived',
            'published_at' => $advertisement->starts_at,
            'expires_at' => $advertisement->ends_at,
            'cta_label' => $advertisement->link_url ? ($advertisement->cta_label ?: 'Learn more') : null,
            'cta_url' => $advertisement->link_url,
            'is_sponsored' => true,
            'is_pinned' => false,
            'priority' => 0,
        ];

        $post = $advertisement->feedPost;

        if ($post === null) {
            $post = $this->feed->publish($actor, $attributes, [], $tagIds ?? []);
            $advertisement->forceFill(['feed_post_id' => $post->id])->saveQuietly();
        } else {
            if ($post->body !== $postBody || $post->title !== $advertisement->title) {
                $attributes['edited_at'] = now();
            }

            $this->feed->savePost($post, $attributes, $tagIds);
        }

        $post->refresh();
        $this->feed->notifyTags($post);

        return $post;
    }

    private function nullableMultilineString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim(str_replace("\r\n", "\n", $value));

        return $trimmed === '' ? null : $trimmed;
    }

    private function storeImage(Request $request, ?string $imageUrl): string
    {
        if ($request->hasFile('image')) {
            return app(FileUploadService::class)->upload($request->file('image'), self::IMAGE_DIRECTORY);
        }

        return (string) $imageUrl;
    }

    private function deleteStoredImage(Advertisement $advertisement): void
    {
        $path = (string) $advertisement->image_path;

        if ($path === '' || str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, '/')) {
            return;
        }

        app(FileUploadService::class)->delete($path);
    }

    private function isAllowedLink(string $url): bool
    {
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return true;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true);
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function validationError(array $errors): JsonResponse
    {
        return $this->errorResponse(
            message: 'The given data was invalid.',
            errors: $errors,
            code: Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }

    private function parseMoment(string $value): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
