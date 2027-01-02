<?php

use App\Http\Controllers\Api\V1\Compat\AccountController;
use App\Http\Controllers\Api\V1\Compat\AdvertisementController;
use App\Http\Controllers\Api\V1\Compat\AuthController;
use App\Http\Controllers\Api\V1\Compat\BookingController;
use App\Http\Controllers\Api\V1\Compat\CalendarController;
use App\Http\Controllers\Api\V1\Compat\ClubController;
use App\Http\Controllers\Api\V1\Compat\CommunityController;
use App\Http\Controllers\Api\V1\Compat\CourtController;
use App\Http\Controllers\Api\V1\Compat\CourtExceptionController;
use App\Http\Controllers\Api\V1\Compat\DiscoveryController;
use App\Http\Controllers\Api\V1\Compat\FeedbackController;
use App\Http\Controllers\Api\V1\Compat\FeedController;
use App\Http\Controllers\Api\V1\Compat\GeoController;
use App\Http\Controllers\Api\V1\Compat\GuestBookingController;
use App\Http\Controllers\Api\V1\Compat\MatchController;
use App\Http\Controllers\Api\V1\Compat\MembershipController;
use App\Http\Controllers\Api\V1\Compat\MyPaymentController;
use App\Http\Controllers\Api\V1\Compat\NotificationController;
use App\Http\Controllers\Api\V1\Compat\OpenPlayController;
use App\Http\Controllers\Api\V1\Compat\OpenPlayQueueController;
use App\Http\Controllers\Api\V1\Compat\OrganizerCourtBookingController;
use App\Http\Controllers\Api\V1\Compat\OrganizerMoneyController;
use App\Http\Controllers\Api\V1\Compat\OrganizerPaymentMethodController;
use App\Http\Controllers\Api\V1\Compat\OrganizerReceiptController;
use App\Http\Controllers\Api\V1\Compat\OrganizerSignupController;
use App\Http\Controllers\Api\V1\Compat\OwnerSignupController;
use App\Http\Controllers\Api\V1\Compat\PaymentMethodController;
use App\Http\Controllers\Api\V1\Compat\PlatformController;
use App\Http\Controllers\Api\V1\Compat\PlayerAuthController;
use App\Http\Controllers\Api\V1\Compat\PlayerBookingController;
use App\Http\Controllers\Api\V1\Compat\PlayerClubController;
use App\Http\Controllers\Api\V1\Compat\PlayerDirectoryController;
use App\Http\Controllers\Api\V1\Compat\PlayerHomeController;
use App\Http\Controllers\Api\V1\Compat\PlayerProfileController;
use App\Http\Controllers\Api\V1\Compat\PlayerSearchController;
use App\Http\Controllers\Api\V1\Compat\RankingController;
use App\Http\Controllers\Api\V1\Compat\ReportController;
use App\Http\Controllers\Api\V1\Compat\StaffController;
use App\Http\Controllers\Api\V1\Compat\SubscriptionController;
use App\Http\Controllers\Api\V1\Compat\TournamentController;
use App\Http\Controllers\Api\V1\Compat\TournamentDivisionController;
use App\Http\Controllers\Api\V1\Compat\TournamentPaymentController;
use App\Http\Controllers\Api\V1\Compat\TwoStepController;
use App\Http\Controllers\EmailUnsubscribeController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Frontend compatibility routes (/api/v1/*)
|--------------------------------------------------------------------------
|
| The SPA in packages/api calls resource-first URLs (/auth/login, /me,
| /clubs/{club}/courts). These routes serve exactly that contract on top of
| the same models and session as the role-scoped API, so the frontend can run
| against the real backend without any page changing.
|
| A "club" here is a venue tenant: its courts, staff, bookings and
| subscription are all tenant-scoped.
|
*/

Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:login')
    ->name('compat.auth.login');
Route::post('/auth/google', [AuthController::class, 'google'])
    ->middleware('throttle:login')
    ->name('compat.auth.google');
Route::get('/auth/google/redirect', [AuthController::class, 'googleRedirect'])
    ->middleware('throttle:login')
    ->name('compat.auth.google.redirect');
Route::get('/auth/google/callback', [AuthController::class, 'googleCallback'])
    ->middleware(['web', 'throttle:login'])
    ->name('compat.auth.google.callback');
Route::post('/auth/register', [PlayerAuthController::class, 'register'])
    ->middleware('throttle:register')
    ->name('compat.auth.register');
Route::post('/auth/register/check-email', [PlayerAuthController::class, 'checkEmail'])
    ->middleware('throttle:register')
    ->name('compat.auth.register.check_email');
Route::post('/auth/register/start', [PlayerAuthController::class, 'startRegistration'])
    ->middleware('throttle:register')
    ->name('compat.auth.register.start');
Route::post('/auth/register/verify', [PlayerAuthController::class, 'verifyRegistration'])
    ->middleware('throttle:email-verification')
    ->name('compat.auth.register.verify');
Route::post('/auth/register/resend', [PlayerAuthController::class, 'resendRegistration'])
    ->middleware('throttle:email-verification')
    ->name('compat.auth.register.resend');
Route::post('/auth/register/complete', [PlayerAuthController::class, 'completeRegistration'])
    ->middleware('throttle:register')
    ->name('compat.auth.register.complete');
Route::post('/owner-signup/code', [OwnerSignupController::class, 'code'])
    ->middleware('throttle:register')
    ->name('compat.owner_signup.code');
Route::post('/owner-signup/verify', [OwnerSignupController::class, 'verify'])
    ->middleware('throttle:email-verification')
    ->name('compat.owner_signup.verify');
Route::post('/owner-signup/google/code', [OwnerSignupController::class, 'googleOwnerCode'])
    ->middleware('throttle:register')
    ->name('compat.owner_signup.google_code');
Route::post('/owner-signup/google/verify', [OwnerSignupController::class, 'googleOwnerVerify'])
    ->middleware('throttle:email-verification')
    ->name('compat.owner_signup.google_verify');
Route::post('/owner-signup', [OwnerSignupController::class, 'store'])
    ->middleware('throttle:resource-creation')
    ->name('compat.owner_signup.store');
// Organizer sign-up: verifies email via 6-digit code, then waits locked until a Super Admin approves it.
Route::post('/organizer-signup/code', [OrganizerSignupController::class, 'code'])
    ->middleware('throttle:register')
    ->name('compat.organizer_signup.code');
Route::post('/organizer-signup/verify', [OrganizerSignupController::class, 'verify'])
    ->middleware('throttle:email-verification')
    ->name('compat.organizer_signup.verify');
Route::post('/organizer-signup', [OrganizerSignupController::class, 'store'])
    ->middleware('throttle:resource-creation')
    ->name('compat.organizer_signup.store');
Route::get('/organizer-signup/status', [OrganizerSignupController::class, 'status'])
    ->middleware('throttle:public-api')
    ->name('compat.organizer_signup.status');
Route::post('/auth/forgot-password', [PlayerAuthController::class, 'forgotPassword'])
    ->middleware('throttle:forgot-password')
    ->name('compat.auth.forgot_password');
Route::post('/auth/reset-password', [PlayerAuthController::class, 'resetPassword'])
    ->middleware('throttle:password-reset')
    ->name('compat.auth.reset_password');

// Open to visitors: browsing venues and checking what is free needs no account.
Route::middleware('throttle:public-api')->group(function (): void {
    Route::get('/platform/settings', [PlatformController::class, 'settings'])->name('compat.platform.settings');
    Route::get('/announcements', [PlatformController::class, 'publicAnnouncements'])->name('compat.announcements');
    // The player home carousel: only the ads showing right now, in the order the Super Admin set.
    Route::get('/advertisements', [AdvertisementController::class, 'index'])->name('compat.advertisements');
    // The community feed: visitors read the posts made for everyone.
    Route::get('/feed', [FeedController::class, 'index'])->name('compat.feed.index');
    Route::get('/feed/{post}', [FeedController::class, 'show'])->where('post', '[0-9]+|pst-[a-z0-9]+')->name('compat.feed.show');
    Route::get('/tournaments', [TournamentController::class, 'index'])->name('compat.tournaments.index');
    // Open play browsing moved to the v2 controller (routes/api/v1/open-play.php):
    // GET /open-play and GET /open-play/{session} are served there now. Joining
    // still runs through the signed-in action routes below.
    Route::get('/rankings', [RankingController::class, 'index'])->name('compat.rankings.index');
    // The signed "Stop emails like this" link. GET shows a page; mail apps' one-click POSTs.
    Route::match(['get', 'post'], '/email/unsubscribe/{user}/{category}', EmailUnsubscribeController::class)
        ->whereNumber('user')
        ->middleware('signed:relative')
        ->name('email.unsubscribe');
    Route::get('/rankings/areas', [RankingController::class, 'areas'])->name('compat.rankings.areas');
    Route::get('/geo/reverse', [GeoController::class, 'reverse'])->name('compat.geo.reverse');
    Route::get('/geo/{level}', [GeoController::class, 'index'])->name('compat.geo.index');
    Route::get('/discovery/amenities', [DiscoveryController::class, 'amenities'])->name('compat.discovery.amenities');
    Route::get('/discovery/courts', [DiscoveryController::class, 'courts'])->name('compat.discovery.courts');
    // A venue's (or a linked community's) public page: guests get the same page as members, without a membership.
    Route::get('/discovery/clubs/{type}/{slug}', [CommunityController::class, 'show'])->name('compat.community.show');
    Route::get('/courts/{court}', [DiscoveryController::class, 'court'])->name('compat.courts.public');
    Route::get('/courts/{court}/availability', [DiscoveryController::class, 'availability'])->name('compat.courts.public_availability');
    Route::get('/venues/{slug}/booking-day', [PlayerBookingController::class, 'day'])->name('compat.venues.booking_day');
    Route::get('/organizers/{type}/{id}/sessions', [OpenPlayController::class, 'organizerSessions'])->name('compat.organizers.sessions');
    Route::get('/bookings/quote', [PlayerBookingController::class, 'quote'])->name('compat.bookings.quote');
});

// Guest booking: no account, a code sent to the email proves it.
Route::post('/guest/code', [GuestBookingController::class, 'code'])
    ->middleware('throttle:email-verification')
    ->name('compat.guest.code');
Route::post('/guest/bookings', [GuestBookingController::class, 'store'])
    ->middleware('throttle:resource-creation')
    ->name('compat.guest.store');
Route::post('/guest/booking', [GuestBookingController::class, 'find'])
    ->middleware('throttle:public-api')
    ->name('compat.guest.show');
Route::post('/guest/booking/receipt', [GuestBookingController::class, 'sendReceipt'])
    ->middleware('throttle:resource-creation')
    ->name('compat.guest.receipt');
Route::post('/guest/booking/cancel', [GuestBookingController::class, 'cancelBooking'])
    ->middleware('throttle:sensitive')
    ->name('compat.guest.cancel');

Route::middleware(['auth:sanctum', 'compat.active', 'throttle:api'])->group(function (): void {
    // ----------------------------------------------------------------
    // Shared Authenticated Account & Discovery Routes (any active role)
    // ----------------------------------------------------------------
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('compat.auth.logout');
    Route::post('/auth/verify', [PlayerAuthController::class, 'verify'])
        ->middleware('throttle:email-verification')
        ->name('compat.auth.verify');
    Route::post('/auth/verify/resend', [PlayerAuthController::class, 'resend'])
        ->middleware('throttle:email-verification')
        ->name('compat.auth.verify_resend');
    Route::get('/me', [AuthController::class, 'me'])->name('compat.me');
    Route::patch('/account', [AccountController::class, 'update'])->name('compat.account.update');
    Route::patch('/account/gender', [AccountController::class, 'setGender'])
        ->middleware('throttle:resource-creation')
        ->name('compat.account.gender');
    Route::post('/account/avatar', [AccountController::class, 'uploadAvatar'])
        ->middleware('throttle:resource-creation')
        ->name('compat.account.avatar.upload');
    Route::delete('/account/avatar', [AccountController::class, 'removeAvatar'])
        ->name('compat.account.avatar.delete');
    Route::post('/account/password', [AccountController::class, 'changePassword'])
        ->middleware('throttle:sensitive')
        ->name('compat.account.password');
    // Two-step sign-in for platform admins.
    Route::middleware(['role:admin,sysadmin', 'throttle:sensitive'])->group(function (): void {
        Route::post('/account/two-step/setup', [TwoStepController::class, 'setup'])->name('compat.account.two_step.setup');
        Route::post('/account/two-step/confirm', [TwoStepController::class, 'confirm'])->name('compat.account.two_step.confirm');
        Route::post('/account/two-step/disable', [TwoStepController::class, 'disable'])->name('compat.account.two_step.disable');
    });

    Route::get('/notifications', [NotificationController::class, 'index'])->name('compat.notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('compat.notifications.read_all');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->name('compat.notifications.read');
    Route::get('/notification-preferences', [NotificationController::class, 'preferences'])->name('compat.notification_preferences.show');
    Route::put('/notification-preferences', [NotificationController::class, 'updatePreferences'])->name('compat.notification_preferences.update');

    // The community feed: what each account may post as is decided in FeedAccess.
    Route::get('/feed/options', [FeedController::class, 'options'])->name('compat.feed.options');
    // How many posts are new since this person last opened the feed, and marking it opened.
    Route::get('/feed/unread-count', [FeedController::class, 'unreadCount'])->name('compat.feed.unread_count');
    Route::post('/feed/seen', [FeedController::class, 'markSeen'])->name('compat.feed.seen');
    // Administrators find people to tag. Only name, role, photo and venue or club come back.
    Route::get('/feed/people', [FeedController::class, 'people'])->middleware('throttle:feed-reaction')->name('compat.feed.people');
    Route::post('/feed', [FeedController::class, 'store'])->middleware('throttle:feed-post')->name('compat.feed.store');
    Route::post('/feed/reports', [FeedController::class, 'report'])->middleware('throttle:feed-report')->name('compat.feed.report');
    Route::patch('/feed/comments/{comment}', [FeedController::class, 'updateComment'])->whereNumber('comment')->middleware('throttle:feed-comment')->name('compat.feed.comments.update');
    Route::delete('/feed/comments/{comment}', [FeedController::class, 'destroyComment'])->whereNumber('comment')->name('compat.feed.comments.destroy');
    Route::patch('/feed/{post}', [FeedController::class, 'update'])->whereNumber('post')->middleware('throttle:feed-comment')->name('compat.feed.update');
    Route::delete('/feed/{post}', [FeedController::class, 'destroy'])->whereNumber('post')->name('compat.feed.destroy');
    Route::put('/feed/{post}/reaction', [FeedController::class, 'react'])->whereNumber('post')->middleware('throttle:feed-reaction')->name('compat.feed.react');
    Route::delete('/feed/{post}/reaction', [FeedController::class, 'unreact'])->whereNumber('post')->middleware('throttle:feed-reaction')->name('compat.feed.unreact');
    Route::post('/feed/{post}/shares', [FeedController::class, 'share'])->whereNumber('post')->middleware('throttle:feed-reaction')->name('compat.feed.share');
    Route::get('/feed/{post}/comments', [FeedController::class, 'comments'])->whereNumber('post')->name('compat.feed.comments.index');
    Route::post('/feed/{post}/comments', [FeedController::class, 'storeComment'])->whereNumber('post')->middleware('throttle:feed-comment')->name('compat.feed.comments.store');

    Route::get('/players', [PlayerSearchController::class, 'index'])->name('compat.players.search');
    Route::get('/players/{player}/stats', [MatchController::class, 'stats'])->name('compat.players.stats');
    Route::get('/discovery/clubs', [CommunityController::class, 'index'])->name('compat.community.index');
    Route::get('/venues/{venue}/court-options', [CommunityController::class, 'courtOptions'])->name('compat.venues.court_options');
    Route::get('/venues/{venue}/hours', [CommunityController::class, 'hours'])->name('compat.venues.hours');
    // Any active member of a club (player, owner, staff, organizer, admin) can read
    // the active member/admin roster; controller enforces membership and redacts private fields.
    Route::get('/organizers/{type}/{id}/members', [MembershipController::class, 'members'])->name('compat.membership.members');

    // Players and organizers both open receipts; the controller checks whose it is.
    Route::get('/tournaments/{tournament}/entries/{participant}/receipt', [TournamentController::class, 'entryReceipt'])->whereNumber('participant')->name('compat.tournaments.entry_receipt');

    // ----------------------------------------------------------------
    // Player-Only Compat Routes (role:player)
    // ----------------------------------------------------------------
    Route::middleware('role:player')->group(function (): void {
        Route::get('/player/clubs', [PlayerClubController::class, 'index'])->name('compat.player.clubs');
        Route::get('/player/matches', [MatchController::class, 'playerIndex'])->name('compat.matches.mine');
        Route::get('/player/profile', [PlayerProfileController::class, 'show'])->name('compat.player.profile.show');
        Route::patch('/player/profile', [PlayerProfileController::class, 'update'])->name('compat.player.profile.update');
        Route::patch('/player/location', [PlayerProfileController::class, 'updateLocation'])->name('compat.player.location');
        Route::get('/player/home', [PlayerHomeController::class, 'show'])->name('compat.player.home');

        Route::post('/organizers/{type}/{id}/join', [MembershipController::class, 'join'])->name('compat.membership.join');
        Route::post('/organizers/community/{id}/membership/receipt', [MembershipController::class, 'receipt'])->name('compat.membership.receipt');
        Route::post('/organizers/{type}/{id}/leave', [MembershipController::class, 'leave'])->name('compat.membership.leave');

        Route::post('/tournaments/{tournament}/register', [TournamentController::class, 'register'])->name('compat.tournaments.register');
        Route::post('/tournaments/{tournament}/withdraw', [TournamentController::class, 'withdraw'])->name('compat.tournaments.withdraw');

        Route::post('/matches/{match}/confirm-result', [MatchController::class, 'confirm'])->name('compat.matches.confirm');
        Route::post('/matches/{match}/dispute', [MatchController::class, 'dispute'])->name('compat.matches.dispute');
    });

    // ----------------------------------------------------------------
    // Organizer-Only Compat Routes (role:organizer)
    // ----------------------------------------------------------------
    Route::middleware('role:organizer')->group(function (): void {
        Route::get('/organizer/clubs', [PlayerClubController::class, 'organizerIndex'])->name('compat.organizer.clubs');
        Route::get('/organizer/payment-methods', [OrganizerPaymentMethodController::class, 'index'])->name('compat.organizer.payment_methods.index');
        Route::post('/organizer/payment-methods', [OrganizerPaymentMethodController::class, 'store'])->name('compat.organizer.payment_methods.store');
        Route::patch('/organizer/payment-methods/{paymentMethod}', [OrganizerPaymentMethodController::class, 'update'])->name('compat.organizer.payment_methods.update');
        Route::delete('/organizer/payment-methods/{paymentMethod}', [OrganizerPaymentMethodController::class, 'destroy'])->name('compat.organizer.payment_methods.destroy');
        Route::get('/organizer/court-bookings', [OrganizerCourtBookingController::class, 'index'])->name('compat.organizer.court_bookings.index');
        Route::get('/organizer/payment-reviews', [OrganizerReceiptController::class, 'index'])->name('compat.organizer.payment_reviews.index');

        Route::post('/communities/media', [CommunityController::class, 'uploadMedia'])
            ->middleware('throttle:resource-creation')
            ->name('compat.community.media.upload');
        Route::post('/communities', [CommunityController::class, 'store'])->name('compat.community.store');
        Route::patch('/communities/{club}', [CommunityController::class, 'update'])->name('compat.community.update');
        Route::delete('/communities/{club}', [CommunityController::class, 'destroy'])->name('compat.community.destroy');
    });

    // A host's own ledger. Platform admins may read any of them.
    Route::middleware('role:organizer,owner,staff,admin,sysadmin')->group(function (): void {
        Route::get('/organizers/{type}/{id}/payments', [OrganizerMoneyController::class, 'payments'])->name('compat.organizers.payments');
        Route::get('/organizers/{type}/{id}/reports/revenue', [OrganizerMoneyController::class, 'revenue'])->name('compat.organizers.revenue');
    });

    // What the signed-in person paid, whatever their role.
    Route::get('/me/payments', [MyPaymentController::class, 'index'])->name('compat.me.payments');

    // ----------------------------------------------------------------
    // Court Bookings (players for themselves, organizers for their events)
    // ----------------------------------------------------------------
    Route::middleware('role:player,organizer')->group(function (): void {
        Route::get('/player/bookings', [PlayerBookingController::class, 'index'])->name('compat.player.bookings.index');
        Route::post('/bookings', [PlayerBookingController::class, 'store'])->name('compat.bookings.store');
        Route::get('/bookings/{booking}', [PlayerBookingController::class, 'show'])->name('compat.bookings.show');
        Route::post('/bookings/{booking}/receipt', [PlayerBookingController::class, 'receipt'])->name('compat.bookings.receipt');
        Route::post('/bookings/{booking}/cancel', [PlayerBookingController::class, 'cancel'])->name('compat.bookings.cancel');
    });

    // ----------------------------------------------------------------
    // Organizer + Venue (Owner/Staff) Event Management Routes
    // (Organizers for community/personal; Owners/Staff for venue-hosted)
    // ----------------------------------------------------------------
    Route::middleware('role:organizer,owner,staff')->group(function (): void {
        Route::get('/tournaments/hosting-options', [TournamentController::class, 'hostingOptions'])->name('compat.tournaments.hosting_options');
        Route::post('/tournaments', [TournamentController::class, 'store'])->name('compat.tournaments.store');
        Route::post('/tournaments/{tournament}/entries/{participant}/payment/{decision}', [TournamentController::class, 'decideEntryPayment'])->name('compat.tournaments.entry_payment');
        Route::get('/tournaments/{tournament}/payments', [TournamentPaymentController::class, 'index'])->name('compat.tournaments.payments.index');
        Route::post('/tournaments/{tournament}/entries/{participant}/payments', [TournamentPaymentController::class, 'store'])->name('compat.tournaments.payments.store');
        Route::post('/tournaments/{tournament}/entries/{participant}/refund', [TournamentPaymentController::class, 'refund'])->name('compat.tournaments.payments.refund');
        Route::post('/tournaments/{tournament}/court-request/{decision}', [TournamentController::class, 'decideCourts'])->whereIn('decision', ['approve', 'decline'])->name('compat.tournaments.court_request');
        Route::post('/tournaments/{tournament}/start', [TournamentController::class, 'start'])->name('compat.tournaments.start');
        Route::post('/tournaments/{tournament}/cancel', [TournamentController::class, 'cancel'])->name('compat.tournaments.cancel');
        Route::post('/tournaments/{tournament}/divisions/{division}/cancel', [TournamentDivisionController::class, 'cancel'])->whereNumber('division')->name('compat.tournaments.divisions.cancel');
        Route::post('/tournaments/{tournament}/entries/{participant}/division', [TournamentDivisionController::class, 'moveEntry'])->whereNumber('participant')->name('compat.tournaments.entries.division');
        Route::put('/tournaments/{tournament}/court-rules', [TournamentDivisionController::class, 'saveCourtRules'])->name('compat.tournaments.court_rules');
        Route::patch('/tournaments/{tournament}/matches/{match}/court', [TournamentDivisionController::class, 'moveMatch'])->whereNumber('match')->name('compat.tournaments.matches.court');
        Route::patch('/tournaments/{tournament}', [TournamentController::class, 'update'])->name('compat.tournaments.update');
        Route::delete('/tournaments/{tournament}', [TournamentController::class, 'destroy'])->name('compat.tournaments.destroy');

        Route::get('/organizers/{type}/{id}/members/{member}', [MembershipController::class, 'member'])->name('compat.membership.member');
        Route::post('/organizers/{type}/{id}/members/{member}/dues', [MembershipController::class, 'dues'])->name('compat.membership.dues');
        Route::post('/organizers/{type}/{id}/members/{member}/{action}', [MembershipController::class, 'action'])->name('compat.membership.action');
        Route::get('/organizers/{type}/{id}/plans', [MembershipController::class, 'plans'])->name('compat.membership.plans');
        Route::post('/organizers/{type}/{id}/plans', [MembershipController::class, 'storePlan'])->name('compat.membership.plans.store');
        Route::patch('/organizers/{type}/{id}/plans/{plan}', [MembershipController::class, 'updatePlan'])->name('compat.membership.plans.update');

        Route::post('/open-play/{session}/court-fee', [OpenPlayController::class, 'courtFee'])->name('compat.open_play.court_fee');

        Route::post('/matches/{match}/verify', [MatchController::class, 'verify'])->name('compat.matches.verify');
        Route::post('/matches/{match}/scorer', [MatchController::class, 'changeScorer'])->name('compat.matches.scorer');
        Route::post('/matches/{match}/void', [MatchController::class, 'void'])->name('compat.matches.void');
    });

    // ----------------------------------------------------------------
    // Running an open play session. Players host and co-host too; each action
    // checks that the person runs this session or handles its money.
    // ----------------------------------------------------------------
    Route::middleware('role:player,organizer,owner,staff')->group(function (): void {
        Route::post('/open-play/{session}/queue/{command}', [OpenPlayQueueController::class, 'command'])->middleware('offline.hold')->name('compat.open_play.queue.command');
        // Session create/update/delete moved to the v2 controller
        // (routes/api/v1/open-play.php): POST /open-play, PATCH/DELETE /open-play/{session}.
        Route::post('/open-play/{session}/participants', [OpenPlayController::class, 'addParticipant'])->name('compat.open_play.add_participant');
        Route::post('/open-play/{session}/participants/check-in-all', [OpenPlayController::class, 'checkInAll'])->name('compat.open_play.check_in_all');
        Route::post('/open-play/{session}/participants/{participant}/payments', [OpenPlayController::class, 'participantPayment'])->name('compat.open_play.participant_payments');
        Route::post('/open-play/{session}/participants/{participant}/payment/{decision}', [OpenPlayController::class, 'participantPaymentDecision'])->name('compat.open_play.participant_payment_decision');
        Route::post('/open-play/{session}/participants/{participant}/refund', [OpenPlayController::class, 'participantRefund'])->name('compat.open_play.participant_refund');
        Route::post('/open-play/{session}/participants/{participant}/{action}', [OpenPlayController::class, 'participantAction'])->name('compat.open_play.participant_action');
    });

    // ----------------------------------------------------------------
    // Mixed Player / Organizer / Venue Action Routes (per-action checks in controllers; admin & sysadmin blocked)
    // ----------------------------------------------------------------
    Route::middleware('role:player,organizer,owner,staff')->group(function (): void {
        Route::get('/open-play/{session}/queue', [OpenPlayQueueController::class, 'show'])->name('compat.open_play.queue');
        Route::post('/open-play/{session}/{action}', [OpenPlayController::class, 'act'])->name('compat.open_play.action');

        Route::post('/matches', [MatchController::class, 'store'])->name('compat.matches.store');
    });

    // Live scoring actions: any eligible registered scorer (player, organizer, owner, staff, admin, sysadmin)
    // who is assigned as scorer or manager of the match (enforced by MatchController::canScore).
    // Private feedback to CourtFlex. Each person sees only their own; see FeedbackController.
    Route::middleware('role:player,organizer,owner,staff')->group(function (): void {
        Route::get('/feedback', [FeedbackController::class, 'index'])->name('compat.feedback.index');
        Route::post('/feedback', [FeedbackController::class, 'store'])->middleware('throttle:feedback')->name('compat.feedback.store');
        Route::get('/feedback/{feedback}', [FeedbackController::class, 'show'])->whereNumber('feedback')->name('compat.feedback.show');
    });
    // Screenshots: the sender or an Admin. The controller checks which.
    Route::get('/feedback/attachments/{attachment}', [FeedbackController::class, 'attachment'])
        ->whereNumber('attachment')
        ->middleware('role:player,organizer,owner,staff,admin')
        ->name('compat.feedback.attachment');

    Route::middleware('role:player,organizer,owner,staff,admin,sysadmin')->group(function (): void {
        Route::post('/matches/{match}/start', [MatchController::class, 'start'])->name('compat.matches.start');
        Route::post('/matches/{match}/score-events', [MatchController::class, 'score'])->name('compat.matches.score');
        Route::post('/matches/{match}/undo', [MatchController::class, 'undo'])->name('compat.matches.undo');
        Route::post('/matches/{match}/submit-result', [MatchController::class, 'submit'])->name('compat.matches.submit');
    });

    // ----------------------------------------------------------------
    // Venue Portal Routes (Owner-only mutations + Owner/Staff shared desk)
    // ----------------------------------------------------------------
    Route::prefix('clubs/{club}')->middleware('role:owner,staff')->group(function (): void {
        Route::get('/', [ClubController::class, 'show'])->name('compat.clubs.show');
        Route::patch('/', [ClubController::class, 'update'])->name('compat.clubs.update');

        Route::get('/courts', [CourtController::class, 'index'])->name('compat.courts.index');
        Route::post('/courts', [CourtController::class, 'store'])->name('compat.courts.store');
        Route::get('/courts/{court}', [CourtController::class, 'show'])->name('compat.courts.show');
        Route::patch('/courts/{court}', [CourtController::class, 'update'])->name('compat.courts.update');
        Route::put('/courts/{court}/hours', [CourtController::class, 'updateHours'])->name('compat.courts.hours');
        Route::put('/courts/{court}/price-rules', [CourtController::class, 'updatePriceRules'])->name('compat.courts.price_rules');
        Route::get('/courts/{court}/availability', [CourtController::class, 'availability'])->name('compat.courts.availability');

        // Court gallery photos (1 to 5 per court).
        Route::post('/courts/{court}/images', [CourtController::class, 'addImages'])->name('compat.courts.images.add');
        Route::post('/courts/{court}/images/reorder', [CourtController::class, 'reorderImages'])->name('compat.courts.images.reorder');
        Route::delete('/courts/{court}/images/{image}', [CourtController::class, 'deleteImage'])->name('compat.courts.images.delete');

        // Payment channels accepted at checkout.
        Route::get('/payment-methods', [PaymentMethodController::class, 'index'])->name('compat.payment_methods.index');
        Route::post('/payment-methods', [PaymentMethodController::class, 'store'])->name('compat.payment_methods.store');
        Route::patch('/payment-methods/{paymentMethod}', [PaymentMethodController::class, 'update'])->name('compat.payment_methods.update');
        Route::delete('/payment-methods/{paymentMethod}', [PaymentMethodController::class, 'destroy'])->name('compat.payment_methods.destroy');

        Route::get('/court-exceptions', [CourtExceptionController::class, 'index'])->name('compat.court_exceptions.index');
        Route::post('/court-exceptions', [CourtExceptionController::class, 'store'])->name('compat.court_exceptions.store');
        Route::delete('/court-exceptions/{exception}', [CourtExceptionController::class, 'destroy'])->name('compat.court_exceptions.destroy');

        Route::get('/staff', [StaffController::class, 'index'])->name('compat.staff.index');
        Route::post('/staff', [StaffController::class, 'store'])->name('compat.staff.store');
        Route::patch('/staff/{membership}', [StaffController::class, 'update'])->name('compat.staff.update');
        Route::put('/staff/{membership}/credentials', [StaffController::class, 'updateCredentials'])->middleware('throttle:sensitive')->name('compat.staff.credentials');
        Route::delete('/staff/{membership}', [StaffController::class, 'destroy'])->name('compat.staff.destroy');

        Route::get('/players', [PlayerDirectoryController::class, 'index'])->name('compat.players.index');

        Route::get('/subscription', [SubscriptionController::class, 'show'])->name('compat.subscription.show');
        Route::get('/subscription/plans', [SubscriptionController::class, 'plans'])->name('compat.subscription.plans');
        Route::get('/subscription/payment-methods', [SubscriptionController::class, 'paymentMethods'])->name('compat.subscription.payment_methods');
        Route::post('/subscription/plan', [SubscriptionController::class, 'subscribe'])->name('compat.subscription.subscribe');
        Route::post('/subscription/renew', [SubscriptionController::class, 'renew'])->name('compat.subscription.renew');
        Route::post('/subscription/invoices/{invoice}/pay', [SubscriptionController::class, 'payInvoice'])->name('compat.subscription.invoices.pay');
        Route::get('/matches', [MatchController::class, 'clubIndex'])->name('compat.matches.club');
        Route::get('/tournaments', [TournamentController::class, 'clubIndex'])->name('compat.tournaments.club_index');

        Route::get('/calendar', [CalendarController::class, 'show'])->name('compat.calendar.show');
        Route::get('/reports/daily', [ReportController::class, 'show'])->name('compat.reports.daily');

        Route::get('/receipts', [BookingController::class, 'receipts'])->name('compat.bookings.receipts');
        Route::post('/bookings/walk-in', [BookingController::class, 'walkIn'])->name('compat.bookings.walk_in');
        Route::get('/bookings/lookup', [BookingController::class, 'lookup'])->name('compat.bookings.lookup');
        Route::get('/bookings/{booking}', [BookingController::class, 'show'])->name('compat.clubs.bookings.show');
        Route::post('/bookings/{booking}/payments', [BookingController::class, 'recordPayment'])->name('compat.bookings.payments');
        Route::post('/bookings/{booking}/payments/{payment}/adjustments', [BookingController::class, 'adjustPayment'])->name('compat.bookings.payment_adjustments');
        Route::post('/bookings/{booking}/receipt/{action}', [BookingController::class, 'reviewReceipt'])
            ->whereIn('action', ['approve', 'reject'])
            ->name('compat.clubs.bookings.receipt');
        Route::post('/bookings/{booking}/pay-at-court', [BookingController::class, 'payAtCourt'])->name('compat.bookings.pay_at_court');
        Route::post('/bookings/{booking}/cancel', [BookingController::class, 'cancel'])->name('compat.clubs.bookings.cancel');
    });
});

// Public: anyone can open a tournament's page and the hosting options keep the
// dynamic detail route from shadowing the authenticated hosting-options route.
Route::middleware('throttle:live-board')->group(function (): void {
    Route::get('/tournaments/{tournament}', [TournamentController::class, 'show'])->name('compat.tournaments.show');

    // Public: anyone with the link can watch a match and its point history.
    Route::get('/matches/{match}/events', [MatchController::class, 'events'])->name('compat.matches.events');
    Route::get('/matches/{match}', [MatchController::class, 'show'])->name('compat.matches.show');
});
