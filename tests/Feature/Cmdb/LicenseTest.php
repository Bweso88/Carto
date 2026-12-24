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

    public function test_each_threshold_alerts_once_and_catches_up_in_one_message(): void
    {
        Notification::fake();
        $owner = User::factory()->create();
        $license = License::factory()->expiringIn(25)->create(['alert_days' => [90, 30, 7, 0], 'extra_recipients' => ['achats@exemple.cg']]);
        $license->recipients()->attach($owner);
        $alerter = app(LicenseAlerter::class);

        // J-25 : seuils 90 et 30 franchis -> UN seul message
        $results = $alerter->run($this->today());
        $this->assertCount(1, $results);
        Notification::assertSentTo($owner, LicenseExpiring::class, fn ($n, $channels) => $n->daysLeft === 25 && $channels === ['database', 'mail']);
        Notification::assertSentOnDemand(LicenseExpiring::class, fn ($n, $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'achats@exemple.cg' && $channels === ['mail']);
        $this->assertEqualsCanonicalizing([90, 30], LicenseAlert::pluck('threshold')->all());

        // Le lendemain : rien de nouveau
        $this->assertSame([], $alerter->run($this->today()->addDay()));

        // J-7 puis jour J
        $this->assertCount(1, $alerter->run($this->today()->addDays(18)));
        $this->assertCount(1, $alerter->run($this->today()->addDays(25)));
        $this->assertSame([], $alerter->run($this->today()->addDays(26)));
        Notification::assertSentToTimes($owner, LicenseExpiring::class, 3);
        $this->assertEqualsCanonicalizing([$owner->email, 'achats@exemple.cg'], LicenseAlert::first()->recipients);
    }

    public function test_renewal_restarts_the_cycle(): void
    {
        Notification::fake();
        $license = License::factory()->expiringIn(5)->create(['alert_days' => [30, 7]]);
        $license->recipients()->attach(User::factory()->create());
        $alerter = app(LicenseAlerter::class);

        $this->assertCount(1, $alerter->run($this->today()));

        $license->update(['expires_at' => $license->expires_at->addYear()]);
        $this->assertSame([], $alerter->run($this->today()));
        $this->assertCount(1, $alerter->run($this->today()->addYear()->subDays(20)));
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

    public function test_old_expired_and_perpetual_licenses_are_not_alerted(): void
    {
        Notification::fake();
        User::factory()->admin()->create();
        License::factory()->expiringIn(-60)->create();
        License::factory()->perpetual()->create();
        License::factory()->expiringIn(200)->create();
        $recent = License::factory()->expiringIn(-2)->create();

        $results = app(LicenseAlerter::class)->run($this->today());

        $this->assertSame([$recent->id], array_map(fn ($r) => $r['license']->id, $results));
        $this->assertSame(-2, $results[0]['days_left']);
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
            'alert_days_text' => '60, 15 ; 1',
            'recipient_ids' => [$editor->id, $other->id],
            'extra_recipients_text' => "Achats@Exemple.cg\nsecurite@exemple.cg",
        ])->assertRedirect();

        $license = License::sole();
        $this->assertSame([60, 15, 1], $license->alert_days);
        $this->assertSame(['achats@exemple.cg', 'securite@exemple.cg'], $license->extra_recipients);
        $this->assertSame('XAF', $license->currency);
        $this->assertCount(2, $license->recipients);

        $this->actingAs($other)->get(route('licenses.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('licenses/Index')
                ->where('licenses.data.0.name', 'Antivirus postes')
                ->where('licenses.data.0.recipients_count', 4));
        $this->actingAs($other)->get(route('licenses.show', $license))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('licenses/Show')->where('license.thresholds', [60, 15, 1]));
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
        $this->assertSame(0, LicenseAlert::count()); // un test n'entre pas dans l'historique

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

        $this->artisan('merimap:license-alerts', ['--dry-run' => true])
            ->expectsOutputToContain('Simulation')
            ->assertSuccessful();
        Notification::assertNothingSent();

        $this->artisan('merimap:license-alerts', ['--date' => $this->today()->subYear()->toDateString()])
            ->expectsOutputToContain('Aucune alerte')
            ->assertSuccessful();

        $this->artisan('merimap:license-alerts')->assertSuccessful();
        Notification::assertCount(1);
    }
}
