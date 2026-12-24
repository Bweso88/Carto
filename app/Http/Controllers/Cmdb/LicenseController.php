<?php

namespace App\Http\Controllers\Cmdb;

use App\Enums\BillingPeriod;
use App\Enums\LicenseStatus;
use App\Enums\LicenseType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cmdb\LicenseRequest;
use App\Http\Resources\LicenseResource;
use App\Models\Application;
use App\Models\License;
use App\Models\User;
use App\Notifications\LicenseExpiring;
use App\Services\Licenses\LicenseAlerter;
use App\Support\CmdbOptions;
use App\Support\Csv;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LicenseController extends Controller
{
    private const SORTS = ['name' => 'name', 'expires' => 'expires_at', 'cost' => 'cost', 'updated' => 'updated_at'];

    public function index(Request $request): Response
    {
        $licenses = $this->filteredQuery($request)
            ->with(['vendor', 'application', 'recipients'])
            ->paginate(25)
            ->withQueryString()
            ->through(fn (License $l) => LicenseResource::make($l)->resolve());

        return Inertia::render('licenses/Index', [
            'licenses' => $licenses,
            'filters' => $this->filters($request),
            'kpis' => $this->kpis(),
            'options' => [
                'licenseTypes' => LicenseType::options(),
                'licenseStatuses' => LicenseStatus::options(),
                'vendors' => CmdbOptions::vendors(),
            ],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $rows = $this->filteredQuery($request)->with(['vendor', 'application', 'recipients'])->lazy()
            ->map(fn (License $l) => [
                $l->name, $l->reference, $l->type->label(), $l->vendor?->name, $l->application?->name,
                $l->quantity, $l->metric, $l->cost, $l->currency, $l->billing_period?->label(),
                $l->starts_at?->toDateString(), $l->expires_at?->toDateString(), $l->daysLeft(), $l->status()->label(),
                $l->auto_renew ? 'Oui' : 'Non',
                $l->recipients->pluck('email')->concat($l->extra_recipients ?? [])->implode(', '),
                $l->notes,
            ]);

        return Csv::download('licences_'.now()->format('Ymd_His').'.csv',
            ['Licence', 'Référence', 'Type', 'Éditeur', 'Application', 'Quantité', 'Unité', 'Coût', 'Devise', 'Périodicité',
                'Début', 'Échéance', 'Jours restants', 'État', 'Renouvellement auto', 'Destinataires', 'Notes'],
            $rows);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('licenses/Form', [
            'license' => null,
            'values' => [
                'type' => LicenseType::Subscription->value,
                'currency' => 'XAF',
                'billing_period' => BillingPeriod::Annual->value,
                'application_id' => $request->query('application_id'),
                'recipient_ids' => [$request->user()->id],
            ],
            'options' => $this->formOptions(),
        ]);
    }

    public function store(LicenseRequest $request): RedirectResponse
    {
        $license = DB::transaction(function () use ($request) {
            $license = License::create($request->licenseData());
            $license->recipients()->sync($request->validated('recipient_ids', []));

            return $license;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => "Licence {$license->name} enregistrée."]);

        return to_route('licenses.show', $license);
    }

    public function show(License $license): Response
    {
        $license->load(['vendor', 'application', 'recipients']);
        ['users' => $users, 'emails' => $emails] = $license->notifiables();

        return Inertia::render('licenses/Show', [
            'license' => LicenseResource::make($license)->resolve(),
            'effectiveRecipients' => [
                'fallback' => $license->recipients->isEmpty() && ! $license->extra_recipients,
                'list' => [...$users->pluck('email')->all(), ...$emails],
            ],
            // Un envoi qui rattrape plusieurs seuils est tracé une fois par seuil : on les regroupe
            'alerts' => $license->alerts()->limit(60)->get()
                ->groupBy(fn ($a) => $a->sent_at->toIso8601String().'|'.$a->expires_at->toDateString())
                ->map(fn ($group) => [
                    'id' => $group->first()->id,
                    'sent_at' => $group->first()->sent_at->toIso8601String(),
                    'expires_at' => $group->first()->expires_at->toDateString(),
                    'thresholds' => $group->pluck('threshold')->sortDesc()->values(),
                    'days_left' => $group->first()->days_left,
                    'recipients' => $group->first()->recipients,
                ])->values()->take(30),
            'mailer' => config('mail.default'),
        ]);
    }

    public function edit(License $license): Response
    {
        $license->load('recipients');

        return Inertia::render('licenses/Form', [
            'license' => ['id' => $license->id, 'name' => $license->name],
            'values' => [
                ...$license->only(['name', 'reference', 'vendor_id', 'application_id', 'quantity', 'metric', 'currency', 'notes']),
                'type' => $license->type->value,
                'billing_period' => $license->billing_period?->value,
                'cost' => $license->cost !== null ? rtrim(rtrim((string) $license->cost, '0'), '.') : null,
                'starts_at' => $license->starts_at?->toDateString(),
                'expires_at' => $license->expires_at?->toDateString(),
                'auto_renew' => $license->auto_renew,
                'alert_days_text' => $license->alert_days ? implode(', ', $license->thresholds()) : '',
                'extra_recipients_text' => implode("\n", $license->extra_recipients ?? []),
                'recipient_ids' => $license->recipients->pluck('id')->all(),
            ],
            'options' => $this->formOptions(),
        ]);
    }

    public function update(LicenseRequest $request, License $license): RedirectResponse
    {
        DB::transaction(function () use ($request, $license) {
            $license->update($request->licenseData());
            $license->recipients()->sync($request->validated('recipient_ids', []));
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => "Licence {$license->name} mise à jour."]);

        return to_route('licenses.show', $license);
    }

    public function destroy(License $license): RedirectResponse
    {
        $license->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => "Licence {$license->name} supprimée."]);

        return to_route('licenses.index');
    }

    /** Envoie tout de suite une alerte de test aux destinataires (rien n'est enregistré dans l'historique). */
    public function testAlert(License $license, LicenseAlerter $alerter): RedirectResponse
    {
        $license->load(['recipients', 'vendor', 'application']);
        $days = $license->daysLeft() ?? 0;
        if ($license->expires_at === null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Cette licence n\'a pas d\'échéance : aucune alerte ne sera envoyée.']);

            return back();
        }

        $result = $alerter->send($license, new LicenseExpiring($license, $days, test: true));

        Inertia::flash('toast', match (true) {
            $result['recipients'] === [] => ['type' => 'error', 'message' => 'Aucun destinataire : désignez au moins une personne.'],
            $result['errors'] !== [] => ['type' => 'error', 'message' => 'Échec d\'envoi pour '.count($result['errors']).' destinataire(s). Vérifiez la configuration e-mail (MAIL_*). '.$result['errors'][0]],
            default => ['type' => 'success', 'message' => 'Alerte de test envoyée à '.implode(', ', $result['recipients']).'.'],
        });

        return back();
    }

    // ----------------------------------------------------------------------

    /** @return array<string, string|null> */
    private function filters(Request $request): array
    {
        return $request->only(['search', 'status', 'type', 'vendor', 'sort']);
    }

    /** @return Builder<License> */
    private function filteredQuery(Request $request): Builder
    {
        $f = $this->filters($request);
        $sort = (string) ($f['sort'] ?? 'expires');
        $column = self::SORTS[ltrim($sort, '-')] ?? 'expires_at';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';

        return License::query()
            ->search($f['search'] ?? null)
            ->when(LicenseStatus::tryFrom((string) ($f['status'] ?? '')), fn ($q, $status) => $q->withStatus($status))
            ->when($f['status'] ?? null, fn ($q, $v) => $v === 'due' ? $q->dueWithin(90) : $q)
            ->when($f['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($f['vendor'] ?? null, fn ($q, $v) => $q->where('vendor_id', $v))
            // Les licences sans échéance passent après celles qui en ont une
            ->when($column === 'expires_at', fn ($q) => $q->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END'))
            ->orderBy($column, $direction)
            ->orderBy('id');
    }

    /** @return array<string, mixed> */
    private function kpis(): array
    {
        $annual = License::query()->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', License::today()->toDateString()))
            ->whereNotNull('cost')->whereIn('billing_period', [BillingPeriod::Annual, BillingPeriod::Monthly])
            ->get(['cost', 'currency', 'billing_period'])
            ->groupBy('currency')
            ->map(fn ($rows) => $rows->sum(fn (License $l) => (float) $l->cost * ($l->billing_period === BillingPeriod::Monthly ? 12 : 1)))
            ->sortDesc();

        return [
            'total' => License::count(),
            'expired' => License::withStatus(LicenseStatus::Expired)->count(),
            'critical' => License::withStatus(LicenseStatus::Critical)->count(),
            'expiring' => License::withStatus(LicenseStatus::Expiring)->count(),
            'annual_cost' => $annual->map(fn ($sum, $cur) => ['currency' => $cur, 'amount' => round($sum, 2)])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        return [
            'licenseTypes' => LicenseType::options(),
            'billingPeriods' => BillingPeriod::options(),
            'vendors' => CmdbOptions::vendors(),
            'applications' => Application::orderBy('name')->get(['id', 'code', 'name'])
                ->map(fn ($a) => ['value' => (string) $a->id, 'label' => "{$a->name} · {$a->code}"])->all(),
            'users' => User::orderBy('name')->get(['id', 'name', 'email'])
                ->map(fn ($u) => ['value' => (string) $u->id, 'label' => $u->name, 'email' => $u->email])->all(),
            'defaultThresholds' => config('merimap.licenses.alert_days'),
        ];
    }
}
