<?php

namespace Tests\Feature\Cmdb;

use App\Enums\LicenseStatus;
use App\Models\Application;
use App\Models\License;
use App\Models\LicenseAlert;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\LicenseExpiring;
use App\Services\Licenses\LicenseAlerter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LicenseTest extends TestCase
{
    use RefreshDatabase;

    private function today(): CarbonImmutable
    {
        return License::today();
    }

    public function test_status_follows_the_expiry_date(): void
    {
        $this->assertSame(LicenseStatus::Expired, License::factory()->expiringIn(-1)->make()->status());
        $this->assertSame(LicenseStatus::Critical, License::factory()->expiringIn(0)->make()->status());
        $this->assertSame(LicenseStatus::Critical, License::factory()->expiringIn(29)->make()->status());
        $this->assertSame(LicenseStatus::Expiring, License::factory()->expiringIn(30)->make()->status());
        $this->assertSame(LicenseStatus::Active, License::factory()->expiringIn(90)->make()->status());
        $this->assertSame(LicenseStatus::Unlimited, License::factory()->perpetual()->make()->status());

        License::factory()->expiringIn(-5)->create();
        License::factory()->expiringIn(10)->create();
        License::factory()->expiringIn(60)->create();
        License::factory()->expiringIn(200)->create();

        $this->assertSame(1, License::withStatus(LicenseStatus::Expired)->count());
        $this->assertSame(1, License::withStatus(LicenseStatus::Critical)->count());
        $this->assertSame(1, License::withStatus(LicenseStatus::Expiring)->count());
        $this->assertSame(1, License::withStatus(LicenseStatus::Active)->count());
        $this->assertSame(3, License::dueWithin(90)->count());
    }

    public function test_reminders_start_three_months_before_then_weekly_until_renewal(): void
    {
        Notification::fake();
        $owner = User::factory()->create();
        $license = License::factory()->expiringIn(100)->create(['extra_recipients' => ['achats@exemple.cg']]);
        $license->recipients()->attach($owner);
        $alerter = app(LicenseAlerter::class);
        $day = fn (int $offset) => $this->today()->addDays($offset);

        // Plus de 3 mois avant : rien
        $this->assertSame([], $alerter->run($day(0)));
        $this->assertSame([], $alerter->run($day(9)));

        // J-90 : premier rappel, à la personne désignée et à l'adresse externe
        $this->assertCount(1, $alerter->run($day(10)));
        Notification::assertSentTo($owner, LicenseExpiring::class, fn ($n, $channels) => $n->daysLeft === 90 && $n->reminder === 1 && $channels === ['database', 'mail']);
        Notification::assertSentOnDemand(LicenseExpiring::class, fn ($n, $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'achats@exemple.cg');
        $this->assertEqualsCanonicalizing([$owner->email, 'achats@exemple.cg'], LicenseAlert::sole()->recipients);

        // Rien pendant 6 jours, puis un rappel par semaine
        foreach (range(11, 16) as $d) {
            $this->assertSame([], $alerter->run($day($d)), "jour {$d}");
        }
        $this->assertSame(2, $alerter->run($day(17))[0]['reminder']);
        $this->assertSame([], $alerter->run($day(18)));
        $this->assertCount(1, $alerter->run($day(24)));

        // Après l'expiration : toujours chaque semaine
        $this->assertCount(1, $alerter->run($day(105)));
        $this->assertSame(-5, LicenseAlert::latest('id')->first()->days_left);
        $this->assertCount(1, $alerter->run($day(112)));
        $this->assertSame([], $alerter->run($day(113)));

        // Mise à jour de l'échéance (renouvellement) : les rappels s'arrêtent
        $license->update(['expires_at' => $license->expires_at->addYear()]);
        $this->assertSame([], $alerter->run($day(119)));
        $this->assertSame([], $alerter->run($day(200)));

        // … et reprennent 3 mois avant la nouvelle échéance, compteur remis à zéro
        $this->assertSame([], $alerter->run($license->fresh()->alertsStartOn()->subDay()));
        $next = $alerter->run($license->fresh()->alertsStartOn());
        $this->assertSame(1, $next[0]['reminder']);
        Notification::assertSentToTimes($owner, LicenseExpiring::class, 6);
    }

    public function test_a_license_registered_late_is_reminded_at_once(): void
    {
        Notification::fake();
        User::factory()->admin()->create();
        $license = License::factory()->expiringIn(-40)->create();

        $this->assertCount(1, app(LicenseAlerter::class)->run($this->today()));
        $this->assertSame($this->today()->addWeek()->toDateString(), $license->fresh()->nextAlertOn()->toDateString());
    }

    public function test_admins_are_warned_when_nobody_is_designated(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $reader = User::factory()->create();
        License::factory()->expiringIn(3)->create();

        app(LicenseAlerter::class)->run($this->today());

        Notification::assertSentTo($admin, LicenseExpiring::class);
        Notification::assertNotSentTo($reader, LicenseExpiring::class);
    }

    public function test_perpetual_and_distant_licenses_are_not_reminded(): void
    {
        Notification::fake();
        User::factory()->admin()->create();
        License::factory()->perpetual()->create();
        License::factory()->expiringIn(91)->create();
        $due = License::factory()->expiringIn(90)->create();

        $results = app(LicenseAlerter::class)->run($this->today());

        $this->assertSame([$due->id], array_map(fn ($r) => $r['license']->id, $results));
    }

    public function test_alert_mail_is_in_french_with_a_link(): void
    {
        $license = License::factory()->expiringIn(15)->create([
            'name' => 'Suite bureautique', 'vendor_id' => Vendor::create(['name' => 'Éditeur X'])->id,
            'cost' => 1500000, 'currency' => 'XAF',
        ]);

        $mail = (new LicenseExpiring($license, 15))->toMail(User::factory()->make());
        $html = (string) $mail->render();

        $this->assertSame('[MeriMap] Licence « Suite bureautique » : expire dans 15 jours', $mail->subject);
        $this->assertStringContainsString('Éditeur X', $html);
        $this->assertStringContainsString('renvoyé chaque semaine jusqu', $html);
        $this->assertStringContainsString(route('licenses.show', $license), $html);
        $this->assertStringContainsString('1 500 000 XAF', str_replace(["\u{202F}", "\u{A0}"], ' ', $html));
        $this->assertSame('a expiré depuis 3 jours', (new LicenseExpiring($license, -3))->headline());
        $this->assertSame('expire aujourd\'hui', (new LicenseExpiring($license, 0))->headline());
    }

    public function test_editors_manage_licenses_and_readers_only_read(): void
    {
        $editor = User::factory()->editor()->create();
        $other = User::factory()->create();
        $app = Application::factory()->create();

        $this->actingAs($other)->get(route('licenses.create'))->assertForbidden();

        $this->actingAs($editor)->post(route('licenses.store'), [
            'name' => 'Antivirus postes',
            'type' => 'subscription',
            'application_id' => $app->id,
            'quantity' => 250,
            'metric' => 'postes',
            'cost' => '4200000',
            'currency' => 'xaf',
            'billing_period' => 'annual',
            'starts_at' => '2026-01-01',
            'expires_at' => '2027-01-01',
            'recipient_ids' => [$editor->id, $other->id],
            'extra_recipients_text' => "Achats@Exemple.cg\nsecurite@exemple.cg",
        ])->assertRedirect();

        $license = License::sole();
        $this->assertSame(['achats@exemple.cg', 'securite@exemple.cg'], $license->extra_recipients);
        $this->assertSame('XAF', $license->currency);
        $this->assertCount(2, $license->recipients);

        $this->actingAs($other)->get(route('licenses.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('licenses/Index')
                ->where('licenses.data.0.name', 'Antivirus postes')
                ->where('licenses.data.0.recipients_count', 4));
        $this->actingAs($other)->get(route('licenses.show', $license))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('licenses/Show')->where('license.alerts_start', '2026-10-03')->where('sentForCurrentExpiry', 0));
        $this->actingAs($other)->get(route('licenses.export'))->assertOk();
    }

    public function test_validation_requires_an_expiry_except_for_perpetual_licenses(): void
    {
        $editor = User::factory()->editor()->create();

        $this->actingAs($editor)->post(route('licenses.store'), ['name' => 'Abonnement', 'type' => 'subscription', 'currency' => 'XAF'])
            ->assertSessionHasErrors('expires_at');
        $this->actingAs($editor)->post(route('licenses.store'), ['name' => 'X', 'type' => 'subscription', 'expires_at' => '2027-01-01', 'extra_recipients_text' => 'pas-une-adresse'])
            ->assertSessionHasErrors('extra_recipients.0');
        $this->actingAs($editor)->post(route('licenses.store'), ['name' => 'Licence à vie', 'type' => 'perpetual', 'currency' => 'EUR'])
            ->assertSessionHasNoErrors();
    }

    public function test_test_alert_reaches_recipients_and_the_bell(): void
    {
        $editor = User::factory()->editor()->create();
        $license = License::factory()->expiringIn(40)->create();
        $license->recipients()->attach($editor);

        $this->actingAs($editor)->post(route('licenses.test-alert', $license))->assertRedirect()
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');
        $this->assertSame(0, LicenseAlert::count()); // un test n'entre pas dans l'historique ni dans le rythme

        $notification = $editor->notifications()->sole();
        $this->assertTrue($notification->data['test']);

        $this->actingAs($editor)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('notifications.unread', 1)
                ->where('notifications.items.0.title', "Licence « {$license->name} »")
                ->has('licenses.items', 1));

        $this->actingAs($editor)->get(route('notifications.open', $notification->id))
            ->assertRedirect(route('licenses.show', $license, absolute: false));
        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_command_supports_dry_run_and_simulated_date(): void
    {
        Notification::fake();
        User::factory()->admin()->create(['email' => 'admin@exemple.cg']);
        License::factory()->expiringIn(10)->create(['name' => 'Sauvegarde']);
        License::factory()->expiringIn(300)->create();

        $this->artisan('merimap:license-alerts', ['--dry-run' => true])
            ->expectsOutputToContain('Simulation')
            ->assertSuccessful();
        Notification::assertNothingSent();

        $this->artisan('merimap:license-alerts', ['--date' => $this->today()->subYear()->toDateString()])
            ->expectsOutputToContain('Aucun rappel')
            ->assertSuccessful();

        $this->artisan('merimap:license-alerts')->assertSuccessful();
        Notification::assertCount(1);
    }
}
