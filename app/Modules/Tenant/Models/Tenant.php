<?php

declare(strict_types=1);

namespace App\Modules\Tenant\Models;

use App\Models\User;
use App\Modules\Delivery\QRMenu\Models\QRMenuTheme;
use App\Modules\Tenant\Subscription\Models\Subscription;
use App\Modules\Tenant\Support\SocialLinks;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * @property array<string, mixed>|null $social_links
 */
class Tenant extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia;

    protected static function newFactory(): Factory
    {
        return TenantFactory::new();
    }

    protected $fillable = [
        'name',
        'description',
        'social_links',
        'logo_url',
        'qr_menu_theme_id',
        'subdomain',
        'custom_domain',
        'custom_domain_verification_token',
        'custom_domain_verified_at',
        'locale',
        'plan',
        'status',
        'eta_cert_path',
        'eta_client_id',
        'eta_client_secret',
        'eta_taxpayer_id',
        'eta_branch_id',
        'kitchen_device_secret',
        'whatsapp_phone_number_id',
        'talabat_webhook_secret',
        'elmenus_webhook_secret',
        'feature_flags',
        'trial_ends_at',
        'grace_period_ends_at',
        'tax_rate',
        'tax_rate_applies_to',
        'service_charge_rate',
        'service_charge_applies_to',
    ];

    protected function casts(): array
    {
        return [
            'feature_flags' => 'array',
            'social_links' => 'array',
            'trial_ends_at' => 'datetime',
            'grace_period_ends_at' => 'datetime',
            'custom_domain_verified_at' => 'datetime',
            'eta_client_secret' => 'encrypted',
            'tax_rate' => 'decimal:2',
            'tax_rate_applies_to' => 'array',
            'service_charge_rate' => 'decimal:2',
            'service_charge_applies_to' => 'array',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('logo')->singleFile();
    }

    public function logoUrl(): ?string
    {
        $url = $this->getFirstMediaUrl('logo');

        if ($url !== '') {
            return $url;
        }

        return $this->logo_url;
    }

    /** @return array<string, string|null> */
    public function socialLinks(): array
    {
        return SocialLinks::present($this->social_links);
    }

    public function publicBaseUrl(): string
    {
        $scheme = parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'https';
        $baseDomain = (string) config('tenant.base_domain');

        return $scheme.'://'.$this->subdomain.'.'.$baseDomain;
    }

    // ── Plan limits ────────────────────────────────────────────────────────────

    public function planLimits(): array
    {
        $limits = match ($this->plan) {
            'enterprise' => [
                'max_users' => PHP_INT_MAX,
                'max_branches' => PHP_INT_MAX,
                'max_orders_per_month' => PHP_INT_MAX,
                'max_packages' => PHP_INT_MAX,
                'max_active_offers' => PHP_INT_MAX,
            ],
            'pro' => [
                'max_users' => 15,
                'max_branches' => 1,
                'max_orders_per_month' => 10000,
                'max_packages' => 100,
                'max_active_offers' => 20,
            ],
            'growth' => [
                'max_users' => 5,
                'max_branches' => 1,
                'max_orders_per_month' => 2000,
                'max_packages' => 30,
                'max_active_offers' => 0,
            ],
            default => [ // starter
                'max_users' => 2,
                'max_branches' => 1,
                'max_orders_per_month' => 500,
                'max_packages' => 0,
                'max_active_offers' => 0,
            ],
        };

        // Feature-flag overrides unlock the feature but not the plan quota.
        // Use the lowest plan that includes the feature so create is not capped at 0.
        if ($limits['max_packages'] === 0 && $this->hasFeature('menu_packages')) {
            $limits['max_packages'] = 30;
        }

        if ($limits['max_active_offers'] === 0 && $this->hasFeature('offers')) {
            $limits['max_active_offers'] = 20;
        }

        return $limits;
    }

    public function hasFeature(string $feature): bool
    {
        // Explicit feature flag override takes precedence
        if (in_array($feature, $this->feature_flags ?? [])) {
            return true;
        }

        return $this->planIncludesFeature($feature);
    }

    private function planIncludesFeature(string $feature): bool
    {
        $starterFeatures = ['pos', 'kitchen_display', 'daily_reports', 'eta_invoice'];
        $growthFeatures = [...$starterFeatures, 'qr_menu', 'whatsapp_ordering', 'delivery', 'customers', 'riders', 'menu_packages'];
        $proFeatures = [...$growthFeatures, 'inventory', 'recipe_costing', 'suppliers', 'staff_shifts', 'audit_log', 'waste_log', 'offers'];
        $enterpriseFeatures = [...$proFeatures, 'multi_branch', 'ai_reports', 'loyalty', 'whatsapp_marketing', 'aggregator_analytics'];

        return match ($this->plan) {
            'enterprise' => in_array($feature, $enterpriseFeatures),
            'pro' => in_array($feature, $proFeatures),
            'growth' => in_array($feature, $growthFeatures),
            default => in_array($feature, $starterFeatures),
        };
    }

    // ── Relations ──────────────────────────────────────────────────────────────

    /** @return BelongsTo<QRMenuTheme, $this> */
    public function qrMenuTheme(): BelongsTo
    {
        return $this->belongsTo(QRMenuTheme::class, 'qr_menu_theme_id');
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function defaultBranch(): HasOne
    {
        return $this->hasOne(Branch::class)->where('is_default', true);
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class)->latestOfMany('created_at');
    }
}
