<?php

declare(strict_types=1);

namespace App\Modules\Tenant\Services;

use App\Modules\Delivery\QRMenu\Services\QRMenuThemeService;
use App\Modules\POS\Orders\Support\OrderCharges;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Models\Tenant;
use App\Modules\Tenant\Subscription\Services\SubscriptionService;
use App\Modules\Tenant\Support\SocialLinks;
use App\Shared\Support\Audit\AuditLogger;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

class TenantSettingsService
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly CustomDomainService $domains,
        private readonly QRMenuThemeService $themes,
    ) {}

    /** @return array<string, mixed> */
    public function show(Tenant $tenant): array
    {
        $qrBranch = $tenant->defaultBranch ?? $tenant->branches()->where('is_active', true)->first();
        $qrBranch = $qrBranch instanceof Branch ? $qrBranch : null;
        $tenant->loadMissing('qrMenuTheme.files');

        return [
            'name' => $tenant->name,
            'description' => $tenant->description,
            'social_links' => $tenant->socialLinks(),
            'logo_url' => $tenant->logoUrl(),
            'subdomain' => $tenant->subdomain,
            'custom_domain' => $tenant->custom_domain,
            'domain' => $this->domains->status($tenant),
            'locale' => $tenant->locale,
            'plan' => $tenant->plan,
            'status' => $tenant->status,
            'whatsapp_phone_number_id' => $tenant->whatsapp_phone_number_id,
            'has_talabat_webhook_secret' => ! empty($tenant->talabat_webhook_secret),
            'has_elmenus_webhook_secret' => ! empty($tenant->elmenus_webhook_secret),
            'tax_rate' => (float) $tenant->tax_rate,
            'tax_rate_applies_to' => $tenant->tax_rate_applies_to ?? OrderCharges::DEFAULT_TAX_RATE_APPLIES_TO,
            'service_charge_rate' => (float) $tenant->service_charge_rate,
            'service_charge_applies_to' => $tenant->service_charge_applies_to ?? OrderCharges::DEFAULT_SERVICE_CHARGE_APPLIES_TO,
            'qr_menu_token' => $qrBranch?->qr_menu_token,
            'qr_menu_url' => $qrBranch?->qrMenuUrl(),
            'qr_menu_theme' => $this->themes->forSettings($tenant->qrMenuTheme),
            'subscription' => $this->subscriptions->currentPlanDetails($tenant),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function update(Tenant $tenant, array $data, int $updatedByUserId): array
    {
        $updates = [];
        $auditFields = [];

        if (isset($data['name'])) {
            $updates['name'] = $data['name'];
            $auditFields[] = 'name';
        }

        if (array_key_exists('description', $data)) {
            $updates['description'] = $data['description'];
            $auditFields[] = 'description';
        }

        if (array_key_exists('social_links', $data)) {
            $updates['social_links'] = SocialLinks::merge($tenant->social_links, $data['social_links']);
            $auditFields[] = 'social_links';
        }

        if (isset($data['locale'])) {
            $updates['locale'] = $data['locale'];
            $auditFields[] = 'locale';
        }

        if (array_key_exists('custom_domain', $data)) {
            $domain = $data['custom_domain'];

            if ($domain !== null && $domain !== '') {
                $domain = strtolower((string) $domain);

                if (Tenant::query()
                    ->where('custom_domain', $domain)
                    ->where('id', '!=', $tenant->id)
                    ->exists()) {
                    throw new InvalidArgumentException('This custom domain is already in use.');
                }
            }

            $this->domains->prepareDomain($tenant, $domain ?: null);
            $auditFields[] = 'custom_domain';
        }

        if (array_key_exists('whatsapp_phone_number_id', $data)) {
            $updates['whatsapp_phone_number_id'] = $data['whatsapp_phone_number_id'];
            $auditFields[] = 'whatsapp_phone_number_id';
        }

        if (array_key_exists('talabat_webhook_secret', $data)) {
            $updates['talabat_webhook_secret'] = $data['talabat_webhook_secret'];
            $auditFields[] = 'talabat_webhook_secret';
        }

        if (array_key_exists('elmenus_webhook_secret', $data)) {
            $updates['elmenus_webhook_secret'] = $data['elmenus_webhook_secret'];
            $auditFields[] = 'elmenus_webhook_secret';
        }

        if (array_key_exists('qr_menu_theme_id', $data)) {
            $updates['qr_menu_theme_id'] = $this->themes->resolveRegistrationId($data['qr_menu_theme_id']);
            $auditFields[] = 'qr_menu_theme_id';
        }

        foreach (['tax_rate', 'tax_rate_applies_to', 'service_charge_rate', 'service_charge_applies_to'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
                $auditFields[] = $field;
            }
        }

        if ($updates !== []) {
            $tenant->update($updates);
        }

        if ($auditFields !== []) {
            AuditLogger::log('tenant.settings_updated', $tenant->fresh(), [
                'updated_by' => $updatedByUserId,
                'fields' => $auditFields,
            ]);
        }

        return $this->show($tenant->fresh());
    }

    /** @return array<string, mixed> */
    public function uploadLogo(Tenant $tenant, UploadedFile $logo, int $updatedByUserId): array
    {
        $tenant->clearMediaCollection('logo');
        $media = $tenant->addMedia($logo)->toMediaCollection('logo');
        $tenant->update(['logo_url' => $media->getUrl()]);

        AuditLogger::log('tenant.logo_uploaded', $tenant->fresh(), [
            'updated_by' => $updatedByUserId,
        ]);

        return $this->show($tenant->fresh());
    }

    /** @return array<string, mixed> */
    public function deleteLogo(Tenant $tenant, int $updatedByUserId): array
    {
        $tenant->clearMediaCollection('logo');
        $tenant->update(['logo_url' => null]);

        AuditLogger::log('tenant.logo_deleted', $tenant->fresh(), [
            'updated_by' => $updatedByUserId,
        ]);

        return $this->show($tenant->fresh());
    }
}
