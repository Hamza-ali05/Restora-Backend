<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TenantAgreementController extends Controller
{
    public function show(Tenant $tenant): JsonResponse
    {
        return response()->json([
            'agreement' => $this->agreementPayload($tenant),
        ]);
    }

    public function preview(Tenant $tenant): Response
    {
        return response()
            ->view('agreements.tenant', $this->viewData($tenant))
            ->header('Content-Type', 'text/html; charset=UTF-8');
    }

    public function pdf(Tenant $tenant)
    {
        $pdf = Pdf::loadView('agreements.tenant', $this->viewData($tenant))
            ->setPaper('a4')
            ->setOption('isRemoteEnabled', true)
            ->setOption('defaultFont', 'DejaVu Sans');

        $filename = 'Restora-Service-Agreement-'.$tenant->slug.'.pdf';

        return $pdf->download($filename);
    }

    public function uploadSigned(Request $request, Tenant $tenant): JsonResponse
    {
        $this->assertAdminPassword($request);

        $request->validate([
            'signed_agreement' => ['required', 'file', 'mimes:pdf', 'max:10240'],
        ]);

        if ($tenant->signed_agreement_path) {
            Storage::disk('public')->delete($tenant->signed_agreement_path);
        }

        $path = $request->file('signed_agreement')->store('tenant-agreements', 'public');

        $tenant->update([
            'signed_agreement_path' => $path,
            'signed_agreement_uploaded_at' => now(),
        ]);

        return response()->json([
            'message' => 'Signed agreement uploaded.',
            'agreement' => $this->agreementPayload($tenant->fresh()),
        ]);
    }

    public function downloadSigned(Tenant $tenant): BinaryFileResponse
    {
        if (! $tenant->signed_agreement_path || ! Storage::disk('public')->exists($tenant->signed_agreement_path)) {
            abort(404, 'Signed agreement not found.');
        }

        $filename = 'Signed-Agreement-'.$tenant->slug.'.pdf';

        return response()->file(
            Storage::disk('public')->path($tenant->signed_agreement_path),
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$filename.'"',
            ]
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function viewData(Tenant $tenant): array
    {
        $subscription = $tenant->activeSubscription();
        $plan = $subscription?->plan;

        $restoraLogoPath = public_path('images/restora-logo-light.png');
        $restaurantLogoPath = $tenant->logo
            ? Storage::disk('public')->path($tenant->logo)
            : null;

        $billingPeriod = $subscription?->billing_period === 'yearly' ? 'Yearly' : 'Monthly';
        $currency = $plan?->currency ?? 'PKR';
        $amount = $subscription ? (float) $subscription->amount : 0;
        $listPrice = $subscription && $plan
            ? ($subscription->billing_period === 'yearly'
                ? (float) $plan->price_yearly
                : (float) $plan->price_monthly)
            : 0;
        $discount = (float) ($subscription?->discount_percent ?? 0);

        $address = collect([
            $tenant->address_line_1,
            $tenant->address_line_2,
        ])->filter()->implode(', ');

        $agreementNumber = 'RST-AGR-'.strtoupper(substr(str_replace('-', '', $tenant->id), 0, 8));

        return [
            'tenant' => $tenant,
            'plan' => $plan,
            'subscription' => $subscription,
            'billingPeriod' => $billingPeriod,
            'currency' => $currency,
            'amount' => $amount,
            'listPrice' => $listPrice,
            'discount' => $discount,
            'address' => $address,
            'agreementNumber' => $agreementNumber,
            'agreementDate' => now()->format('d F Y'),
            'effectiveDate' => $subscription?->starts_at?->format('d F Y') ?? now()->format('d F Y'),
            'renewalDate' => $subscription?->renews_at?->format('d F Y') ?? '—',
            'features' => is_array($plan?->features) ? $plan->features : [],
            'restoraLogoSrc' => is_file($restoraLogoPath) ? $this->fileToDataUri($restoraLogoPath) : null,
            'restaurantLogoSrc' => $restaurantLogoPath && is_file($restaurantLogoPath)
                ? $this->fileToDataUri($restaurantLogoPath)
                : null,
            'isPdf' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function agreementPayload(Tenant $tenant): array
    {
        $subscription = $tenant->activeSubscription();
        $plan = $subscription?->plan;

        return [
            'tenant_id' => $tenant->id,
            'tenant_name' => $tenant->name,
            'owner_name' => $tenant->owner_name,
            'logo' => $tenant->logoUrl(),
            'agreement_number' => 'RST-AGR-'.strtoupper(substr(str_replace('-', '', $tenant->id), 0, 8)),
            'plan_name' => $plan?->name,
            'billing_period' => $subscription?->billing_period,
            'amount' => $subscription ? (float) $subscription->amount : null,
            'currency' => $plan?->currency ?? 'PKR',
            'discount_percent' => (float) ($subscription?->discount_percent ?? 0),
            'features' => is_array($plan?->features) ? $plan->features : [],
            'effective_date' => $subscription?->starts_at?->toDateString(),
            'renewal_date' => $subscription?->renews_at?->toDateString(),
            // Relative paths keep the SPA origin (and session cookies) via the Vite proxy.
            'preview_url' => "/api/platform/tenants/{$tenant->id}/agreement/preview",
            'pdf_url' => "/api/platform/tenants/{$tenant->id}/agreement/pdf",
            'has_signed_agreement' => (bool) $tenant->signed_agreement_path,
            'signed_agreement_url' => $tenant->signedAgreementUrl(),
            'signed_agreement_uploaded_at' => $tenant->signed_agreement_uploaded_at?->toIso8601String(),
        ];
    }

    protected function fileToDataUri(string $path): string
    {
        $mime = mime_content_type($path) ?: 'image/png';
        $data = base64_encode((string) file_get_contents($path));

        return "data:{$mime};base64,{$data}";
    }

    protected function assertAdminPassword(Request $request): void
    {
        $request->validate([
            'admin_password' => ['required', 'string'],
        ]);

        $user = $request->user();

        if (! $user || ! Hash::check($request->input('admin_password'), $user->password)) {
            throw ValidationException::withMessages([
                'admin_password' => ['Platform admin password is incorrect.'],
            ]);
        }
    }
}
