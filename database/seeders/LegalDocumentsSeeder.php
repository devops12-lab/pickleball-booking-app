<?php

namespace Database\Seeders;

use App\Models\LegalDocument;
use App\Services\Legal\HtmlSanitizer;
use Illuminate\Database\Seeder;

/**
 * Seeds the first published version of the privacy policy and the terms, so
 * the public pages and registration acceptance work out of the box.
 *
 * THE CONTENT IS PLACEHOLDER TEXT: it reflects CourtFlex's actual behaviour
 * (DPA 2012 framing, manual subscription renewals) but MUST be reviewed and
 * replaced by the business owner or a lawyer before going live.
 */
class LegalDocumentsSeeder extends Seeder
{
    public function run(): void
    {
        $sanitizer = new HtmlSanitizer;

        LegalDocument::query()->firstOrCreate(
            ['type' => 'privacy_policy', 'version' => 1],
            [
                'title' => 'Privacy Policy',
                'status' => 'published',
                'effective_at' => now()->toDateString(),
                'published_at' => now(),
                'content' => $sanitizer->clean(<<<'HTML'
                    <p><strong>DRAFT — pending business/legal review.</strong> This policy describes how CourtFlex handles personal data under the Philippines' Data Privacy Act of 2012 (RA 10173). Replace this text with the reviewed version before official publication.</p>
                    <h2>1. Who we are</h2>
                    <p>CourtFlex is a pickleball court management platform operated in the Philippines. Contact: <strong>support@courtflex.test</strong> / <strong>0917 555 0100</strong> (placeholder — update before publication).</p>
                    <h2>2. Information we collect</h2>
                    <ul>
                    <li><strong>Account information:</strong> name, email address, optional phone number, and the gender you choose for your default avatar.</li>
                    <li><strong>Player location:</strong> the barangay, city/municipality and province you register as your ranking home. We use normalized geographic identifiers (PSGC codes), not your street address, and we do not display your exact address publicly.</li>
                    <li><strong>Bookings and participation:</strong> courts you book, open play sessions and tournaments you join, and the receipts you upload.</li>
                    <li><strong>Payments:</strong> payment channel, amount, transaction reference and payment status. We do not store card numbers or wallet credentials.</li>
                    <li><strong>Technical data:</strong> session cookies needed to keep you signed in, and limited local storage on your device for offline functionality.</li>
                    </ul>
                    <h2>3. How we use it</h2>
                    <p>To run your account, bookings, open play and tournaments; to place you on the leaderboards matching your registered location; to let venue staff verify your payments; and to send you service messages (verification codes, booking confirmations).</p>
                    <h2>4. What is public</h2>
                    <p>Your player name, chosen avatar and rating are visible on leaderboards and rosters. If you set your profile to private, you disappear from other people's leaderboards. Your exact home barangay is only shown at city level or wider.</p>
                    <h2>5. Offline storage</h2>
                    <p>The app can store pending bookings and scores on your device so they survive lost connections. Clearing the app's storage removes this pending work — it is never uploaded to third parties.</p>
                    <h2>6. Sharing and third parties</h2>
                    <p>Venue owners and the staff you play with see the payments and bookings relevant to them. Maps open on Google Maps; we do not send your location there unless you tap "Get directions". We do not sell personal data.</p>
                    <h2>7. Retention and deletion</h2>
                    <p>Booking and payment records are kept so venues can meet their accounting obligations. You can ask us to close your account; records required for accounting stay in anonymized form.</p>
                    <h2>8. Your rights</h2>
                    <p>Under the Data Privacy Act you may ask for access to, and correction or deletion of, your personal data, and lodge a complaint with the National Privacy Commission. Contact us using the details above.</p>
                    <h2>9. Changes</h2>
                    <p>When this policy changes materially, we ask you to accept the new version before continuing to use changed features. The effective date of every version is shown on this page.</p>
                    HTML),
            ],
        );

        LegalDocument::query()->firstOrCreate(
            ['type' => 'terms_and_conditions', 'version' => 1],
            [
                'title' => 'Terms and Conditions',
                'status' => 'published',
                'effective_at' => now()->toDateString(),
                'published_at' => now(),
                'content' => $sanitizer->clean(<<<'HTML'
                    <p><strong>DRAFT — pending business/legal review.</strong> These terms govern your use of CourtFlex. Replace this text with the reviewed version before official publication.</p>
                    <h2>1. Eligibility</h2>
                    <p>You need an active account to book, join open play or enter tournaments. Give accurate details and keep your password private.</p>
                    <h2>2. Bookings</h2>
                    <p>Bookings are paid directly at the venue or through the channels the venue lists. Cancellation windows are set by each venue and shown before you pay. Court fees and session fees are separate.</p>
                    <h2>3. Open play and tournaments</h2>
                    <p>Organizers set eligibility, fees and formats. Check in on time: unclaimed slots may be given to the waitlist. Results you submit must be true — confirmed scores update your rating.</p>
                    <h2>4. Rankings integrity</h2>
                    <p>One rating per player per format, based on confirmed results only. Do not submit false results, farm ratings, or move your registered location repeatedly to easier leaderboards; location changes are rate-limited and logged, and manipulation may lead to suspension.</p>
                    <h2>5. Payments and subscriptions</h2>
                    <p>Subscription plans for venues are billed manually per invoice; venue owners are responsible for paying on time. Player entry fees are paid to the organizer by the channels they list.</p>
                    <h2>6. Conduct</h2>
                    <p>Treat players, staff and venues with respect. CourtFlex may suspend accounts that abuse players, venues or the platform.</p>
                    <h2>7. Availability and liability</h2>
                    <p>We aim for high availability but do not guarantee uninterrupted service. CourtFlex is not a party to disputes between players, organizers and venues; we may help resolve them but payment obligations run between those parties.</p>
                    <h2>8. Changes</h2>
                    <p>We may update these terms. Material changes require your renewed acceptance; the effective date of every version is shown on this page.</p>
                    <h2>9. Contact</h2>
                    <p>Questions about these terms: <strong>support@courtflex.test</strong> / <strong>0917 555 0100</strong> (placeholder — update before publication).</p>
                    HTML),
            ],
        );
    }
}
