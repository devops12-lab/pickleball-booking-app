<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\OrganizerApplication;
use App\Models\PlayerStatistic;
use App\Models\User;
use App\Services\Mail\EmailSettingsService;
use App\Support\Compat\NotificationService;
use App\Support\Compat\PlatformView;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Organizer sign-up (Join CourtFlex).
 *
 * A person who runs games, a club or a crew asks for an organizer account. The
 * account is created straight away but stays pending: nothing is bookable or
 * hostable until a Super Admin approves the application, and signing in is
 * refused until then.
 */
class OrganizerSignupController extends Controller
{
    use ApiResponse;

    public const TYPES = ['club', 'community', 'academy', 'group'];

    private const CODE_TTL_MINUTES = 10;

    private const VERIFIED_TTL_MINUTES = 30;

    private const RESEND_SECONDS = 60;

    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly EmailSettingsService $mail) {}

    /**
     * `POST /organizer-signup/code` — send a 6-digit email verification code.
     */
    public function code(Request $request): JsonResponse
    {
        $name = trim((string) $request->input('name', ''));
        $email = mb_strtolower(trim((string) $request->input('email', '')));
        $errors = [];

        if (mb_strlen($name) < 2) {
            $errors['name'][] = 'Enter your full name.';
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'][] = 'Enter a valid email. The code goes there.';
        } else {
            $existing = User::query()->where('email', $email)->first();

            if ($existing !== null) {
                $errors['email'][] = $existing->organizer_status === 'pending'
                    ? 'You already applied with this email. We are reviewing it.'
                    : 'This email already has a CourtFlex account. Sign in instead.';
            }
        }

        if ($errors !== []) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: $errors,
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if (Cache::has($this->cooldownKey($email))) {
            return $this->errorResponse(
                message: 'A code was just sent. Wait a minute before asking for another.',
                code: Response::HTTP_TOO_MANY_REQUESTS,
            );
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $verificationId = (string) Str::uuid();
        $sentAt = now();
        $expiresAt = $sentAt->copy()->addMinutes(self::CODE_TTL_MINUTES);

        Cache::put($this->verificationKey($verificationId), [
            'name' => $name,
            'email' => $email,
            'code_hash' => hash('sha256', $code),
            'attempts' => 0,
            'verified_at' => null,
            'used_at' => null,
            'expires_at' => $expiresAt->toIso8601String(),
        ], $expiresAt);

        Cache::put($this->cooldownKey($email), true, $sentAt->copy()->addSeconds(self::RESEND_SECONDS));

        $this->mail->trySend(
            $email,
            'Your CourtFlex organizer sign-up code',
            [
                "Your organizer sign-up code is {$code}.",
                'It expires in 10 minutes.',
            ],
        );

        return $this->successResponse(data: [
            'verification_id' => $verificationId,
            'email' => $email,
            'expires_at' => $expiresAt->toIso8601String(),
            'resend_after' => $sentAt->copy()->addSeconds(self::RESEND_SECONDS)->toIso8601String(),
        ], code: Response::HTTP_CREATED);
    }

    /**
     * `POST /organizer-signup/verify` — verify the 6-digit email code.
     */
    public function verify(Request $request): JsonResponse
    {
        $verificationId = trim((string) $request->input('verification_id', ''));
        $record = $verificationId !== '' ? Cache::get($this->verificationKey($verificationId)) : null;

        if (! is_array($record) || ($record['used_at'] ?? null) !== null) {
            return $this->invalidCode('Ask for a new code.');
        }

        $expiresAt = isset($record['expires_at']) ? CarbonImmutable::parse((string) $record['expires_at']) : null;

        if ($expiresAt === null || $expiresAt->isPast()) {
            Cache::forget($this->verificationKey($verificationId));

            return $this->invalidCode('That code has expired. Ask for a new one.');
        }

        $attempts = (int) ($record['attempts'] ?? 0);

        if ($attempts >= self::MAX_ATTEMPTS) {
            return $this->invalidCode('Too many wrong codes. Ask for a new one.');
        }

        $code = trim((string) $request->input('code', ''));

        if (! hash_equals((string) ($record['code_hash'] ?? ''), hash('sha256', $code))) {
            $attempts++;
            $record['attempts'] = $attempts;
            Cache::put($this->verificationKey($verificationId), $record, $expiresAt);

            return $this->invalidCode(
                "That code doesn't match. ".max(0, self::MAX_ATTEMPTS - $attempts).' tries left.'
            );
        }

        $record['verified_at'] = now()->toIso8601String();
        Cache::put(
            $this->verificationKey($verificationId),
            $record,
            now()->addMinutes(self::VERIFIED_TTL_MINUTES),
        );

        return $this->successResponse(data: ['verified' => true]);
    }

    /**
     * `POST /organizer-signup` — apply for an organizer account.
     */
    public function store(Request $request): JsonResponse
    {
        $name = trim((string) $request->input('name', ''));
        $email = mb_strtolower(trim((string) $request->input('email', '')));
        $phone = preg_replace('/[\s-]/', '', (string) $request->input('phone', ''));
        $password = (string) $request->input('password', '');
        $communityName = trim((string) $request->input('community_name', ''));
        $communityType = trim((string) $request->input('community_type', ''));
        $city = trim((string) $request->input('city', ''));
        $province = trim((string) $request->input('province', ''));
        $about = trim((string) $request->input('about', ''));
        $experience = trim((string) $request->input('experience', ''));
        $socialLink = trim((string) $request->input('social_link', ''));

        $errors = [];

        if (mb_strlen($name) < 2) {
            $errors['name'][] = 'Enter your full name.';
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'][] = 'Enter a valid email. We reply there.';
        } else {
            $existing = User::query()->where('email', $email)->first();

            if ($existing !== null) {
                $errors['email'][] = $existing->organizer_status === 'pending'
                    ? 'You already applied with this email. We are reviewing it.'
                    : 'This email already has a CourtFlex account. Sign in instead.';
            }
        }

        if (! preg_match('/^(\+?63|0)9\d{9}$/', (string) $phone)) {
            $errors['phone'][] = 'Enter your mobile number, like 09171234567.';
        }

        if (mb_strlen($password) < 8 || ! preg_match('/[A-Za-z]/', $password) || ! preg_match('/\d/', $password)) {
            $errors['password'][] = 'Use at least 8 characters with a letter and a number.';
        }

        if ((string) $request->input('password_confirmation', '') !== $password) {
            $errors['password_confirmation'][] = "The passwords don't match.";
        }

        // The form stays short: the crew's own details are set up after approval.
        // Anything sent beyond the account is kept for the reviewer, but optional.
        if (mb_strlen($communityName) > 80) {
            $errors['community_name'][] = 'Keep the name under 80 characters.';
        }

        if ($communityType !== '' && ! in_array($communityType, self::TYPES, true)) {
            $errors['community_type'][] = 'Choose what you run.';
        }

        if (mb_strlen($about) > 600) {
            $errors['about'][] = 'Keep this under 600 characters.';
        }

        if (mb_strlen($experience) > 600) {
            $errors['experience'][] = 'Keep this under 600 characters.';
        }

        if ($socialLink !== '' && mb_strlen($socialLink) > 160) {
            $errors['social_link'][] = 'Keep the link under 160 characters.';
        }

        if ($request->boolean('accept_terms') !== true) {
            $errors['accept_terms'][] = 'Agree to the organizer terms to apply.';
        }

        $verificationId = trim((string) $request->input('verification_id', ''));
        $verification = $verificationId !== '' ? Cache::get($this->verificationKey($verificationId)) : null;

        if (
            ! is_array($verification)
            || ($verification['used_at'] ?? null) !== null
            || ($verification['verified_at'] ?? null) === null
            || (string) ($verification['email'] ?? '') !== $email
        ) {
            $errors['verification_id'][] = 'Verify your email address with the 6-digit code before applying.';
        }

        if ($errors !== []) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: $errors,
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        try {
            $result = $this->createApplication(
                $name, $email, (string) $phone, $password, $communityName, $communityType,
                $city, $province, $about, $experience, $socialLink,
            );
        } catch (UniqueConstraintViolationException) {
            // Two taps at once: the first application was saved, the unique email index stopped the second.
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: ['email' => ['You already applied with this email. We are reviewing it.']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        Cache::forget($this->verificationKey($verificationId));
        Cache::forget($this->cooldownKey($email));

        NotificationService::notifyAdmins(
            null,
            'clubs',
            'organizer_signup',
            'New organizer application',
            "{$result['user']->name} applied for an organizer account.",
            '/organizer-requests',
        );

        $this->mail->trySend(
            $result['user']->email,
            'We received your CourtFlex organizer application',
            [
                "Hi {$result['user']->name},",
                'Thanks for applying to organize on CourtFlex.',
                'Our team reviews every organizer before their account opens. You will get another email as soon as there is a decision.',
                'Nothing else to do for now: sign in with this email once you are approved.',
                PlatformView::supportLine(),
            ],
        );

        return $this->successResponse(
            data: [
                'application_id' => (string) $result['application']->id,
                'status' => 'pending_review',
                'name' => $result['user']->name,
                'email' => $result['user']->email,
                'community_name' => $result['application']->community_name,
                'submitted_at' => $result['application']->created_at?->toIso8601String(),
            ],
            message: 'Application received. We will email you once it is reviewed.',
            code: Response::HTTP_CREATED,
        );
    }

    /**
     * `GET /organizer-signup/status` — how an application is going, by email.
     *
     * Only ever says whether an email has an application and how it was decided;
     * it never confirms account details, so it is safe to call while signed out.
     */
    public function status(Request $request): JsonResponse
    {
        $email = mb_strtolower(trim((string) $request->query('email', '')));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: ['email' => ['Enter a valid email.']],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $user = User::query()->where('email', $email)->first();
        $application = $user === null
            ? null
            : OrganizerApplication::query()->where('user_id', $user->id)->latest('id')->first();

        if ($application === null) {
            return $this->successResponse(data: ['status' => null]);
        }

        return $this->successResponse(data: [
            'status' => $application->status,
            'community_name' => $application->community_name,
            'submitted_at' => $application->created_at?->toIso8601String(),
            'reviewed_at' => $application->reviewed_at?->toIso8601String(),
            'review_note' => $application->status === 'rejected' ? $application->review_note : null,
        ]);
    }

    /**
     * A short, human slug for the application reference, e.g. "ORG-000012".
     */
    public static function reference(OrganizerApplication $application): string
    {
        return 'ORG-'.Str::padLeft((string) $application->id, 6, '0');
    }

    /**
     * The pending organizer account and its application, saved together.
     *
     * @return array{user: User, application: OrganizerApplication}
     */
    private function createApplication(
        string $name, string $email, string $phone, string $password, string $communityName, string $communityType,
        string $city, string $province, string $about, string $experience, string $socialLink,
    ): array {
        return DB::transaction(function () use (
            $name, $email, $phone, $password, $communityName, $communityType,
            $city, $province, $about, $experience, $socialLink,
        ): array {

            $user = User::create([
                'name' => $name,
                'email' => $email,
                'phone' => preg_replace('/^\+63/', '0', (string) $phone),
                'password' => $password,
                'email_verified_at' => now(),
                // The account exists but is locked until a Super Admin approves it.
                'account_status' => 'pending',
                'organizer_status' => 'pending',
            ]);

            PlayerStatistic::firstOrCreate(
                ['user_id' => $user->id],
                ['current_rating' => 1200.00],
            );

            $application = OrganizerApplication::create([
                'user_id' => $user->id,
                // Without a crew name the application reads as the person applying.
                'community_name' => mb_strlen($communityName) >= 2 ? $communityName : $name,
                'community_type' => in_array($communityType, self::TYPES, true) ? $communityType : 'group',
                'city' => $city,
                'province' => $province,
                'about' => $about !== '' ? $about : 'Applied to organize on CourtFlex.',
                'experience' => $experience !== '' ? $experience : null,
                'social_link' => $socialLink !== '' ? $socialLink : null,
                'status' => 'pending',
            ]);

            return ['user' => $user, 'application' => $application];
        });
    }

    private function verificationKey(string $verificationId): string
    {
        return "organizer_signup:code:{$verificationId}";
    }

    private function cooldownKey(string $email): string
    {
        return 'organizer_signup:cooldown:'.sha1($email);
    }

    private function invalidCode(string $message): JsonResponse
    {
        return $this->errorResponse(
            message: $message,
            errors: ['code' => [$message]],
            code: Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
