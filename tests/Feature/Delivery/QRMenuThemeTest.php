<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Platform\Models\PlatformAdmin;
use App\Modules\POS\Menu\Models\MenuCategory;
use App\Modules\POS\Menu\Models\MenuItem;
use App\Modules\POS\Tables\Models\FloorTable;
use App\Modules\Tenant\Models\Branch;
use App\Modules\Tenant\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');

    $this->admin = PlatformAdmin::create([
        'name' => 'Platform Admin',
        'email' => 'themes@restoapp.eg',
        'password' => 'password',
        'is_active' => true,
    ]);
    $this->adminToken = $this->admin->createToken('test', ['platform:*'])->plainTextToken;

    $this->tenant = Tenant::factory()->create([
        'plan' => 'growth',
        'status' => 'active',
    ]);
    $this->branch = Branch::factory()->create([
        'tenant_id' => $this->tenant->id,
        'is_default' => true,
    ]);
    $this->owner = User::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'role' => 'owner',
        'is_active' => true,
    ]);
    $this->ownerToken = $this->owner->createToken('test')->plainTextToken;

    $category = MenuCategory::factory()->create([
        'tenant_id' => $this->tenant->id,
        'is_visible' => true,
    ]);
    MenuItem::factory()->create([
        'tenant_id' => $this->tenant->id,
        'category_id' => $category->id,
        'is_available' => true,
    ]);
    $this->table = FloorTable::factory()->create([
        'tenant_id' => $this->tenant->id,
        'branch_id' => $this->branch->id,
        'status' => 'free',
    ]);
});

it('creates a theme with css files and lists it for admin', function (): void {
    $created = $this->withToken($this->adminToken)
        ->post('/api/v1/admin/qr-menu-themes', [
            'name' => 'Warm',
            'slug' => 'warm',
            'description' => 'Paper and amber.',
            'files' => [
                UploadedFile::fake()->createWithContent('theme.css', "body{background:#fff}\n"),
                UploadedFile::fake()->createWithContent('layout.css', ".item{display:grid}\n"),
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Warm')
        ->assertJsonPath('data.slug', 'warm')
        ->assertJsonPath('data.files.0.filename', 'theme.css')
        ->assertJsonPath('data.files.1.filename', 'layout.css');

    $themeId = $created->json('data.id');

    $this->withToken($this->adminToken)
        ->getJson('/api/v1/admin/qr-menu-themes')
        ->assertOk()
        ->assertJsonPath('data.0.id', $themeId)
        ->assertJsonPath('data.0.restaurants_count', 0);

    $this->get('/api/v1/qr-themes/'.$themeId.'/files/theme.css')
        ->assertOk()
        ->assertHeader('content-type', 'text/css; charset=UTF-8')
        ->assertSee('background:#fff', false);
});

it('replaces a css file and refuses to delete the last one', function (): void {
    $themeId = $this->withToken($this->adminToken)
        ->post('/api/v1/admin/qr-menu-themes', [
            'name' => 'Dark',
            'slug' => 'dark',
            'files' => [
                UploadedFile::fake()->createWithContent('theme.css', "body{color:#fff}\n"),
            ],
        ])
        ->assertCreated()
        ->json('data.id');

    $fileId = $this->withToken($this->adminToken)
        ->post("/api/v1/admin/qr-menu-themes/{$themeId}/files", [
            'files' => [
                UploadedFile::fake()->createWithContent('theme.css', "body{color:#111}\n"),
                UploadedFile::fake()->createWithContent('cards.css', ".card{border:0}\n"),
            ],
        ])
        ->assertOk()
        ->assertJsonCount(2, 'data.files')
        ->json('data.files.1.id');

    $this->get("/api/v1/qr-themes/{$themeId}/files/theme.css")
        ->assertOk()
        ->assertSee('color:#111', false);

    $this->withToken($this->adminToken)
        ->deleteJson("/api/v1/admin/qr-menu-themes/{$themeId}/files/{$fileId}")
        ->assertOk()
        ->assertJsonCount(1, 'data.files');

    $remainingId = $this->withToken($this->adminToken)
        ->getJson("/api/v1/admin/qr-menu-themes/{$themeId}")
        ->json('data.files.0.id');

    $this->withToken($this->adminToken)
        ->deleteJson("/api/v1/admin/qr-menu-themes/{$themeId}/files/{$remainingId}")
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'THEME_FILE_DELETE_FAILED');
});

it('rejects a file that is not css', function (): void {
    $this->withToken($this->adminToken)
        ->post('/api/v1/admin/qr-menu-themes', [
            'name' => 'Broken',
            'slug' => 'broken',
            'files' => [
                UploadedFile::fake()->createWithContent('notes.txt', 'hello'),
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.field', 'files.0');
});

it('lets a restaurant register on a theme and serves that theme on the public menu', function (): void {
    $themeId = $this->withToken($this->adminToken)
        ->post('/api/v1/admin/qr-menu-themes', [
            'name' => 'Classic',
            'slug' => 'classic',
            'files' => [
                UploadedFile::fake()->createWithContent('theme.css', ".menu{font-family:Cairo}\n"),
            ],
        ])
        ->json('data.id');

    $this->getJson("/api/v1/qr/{$this->table->qr_token}/menu")
        ->assertOk()
        ->assertJsonPath('data.theme', null);

    $this->app['auth']->forgetGuards();

    $this->withToken($this->ownerToken)
        ->getJson('/api/v1/qr-menu-themes')
        ->assertOk()
        ->assertJsonPath('data.0.id', $themeId)
        ->assertJsonPath('data.0.slug', 'classic');

    $this->withToken($this->ownerToken)
        ->patchJson('/api/v1/settings', ['qr_menu_theme_id' => $themeId])
        ->assertOk()
        ->assertJsonPath('data.qr_menu_theme.id', $themeId)
        ->assertJsonPath('data.qr_menu_theme.files.0.filename', 'theme.css');

    $this->getJson("/api/v1/qr/{$this->table->qr_token}/menu")
        ->assertOk()
        ->assertJsonPath('data.theme.id', $themeId)
        ->assertJsonPath('data.theme.slug', 'classic')
        ->assertJsonPath('data.theme.files.0.filename', 'theme.css');

    $cssUrl = $this->getJson("/api/v1/qr/{$this->table->qr_token}/menu")->json('data.theme.files.0.url');
    $this->get($cssUrl)->assertOk()->assertSee('font-family:Cairo', false);

    $this->withToken($this->ownerToken)
        ->patchJson('/api/v1/settings', ['qr_menu_theme_id' => null])
        ->assertOk()
        ->assertJsonPath('data.qr_menu_theme', null);

    expect($this->tenant->fresh()->qr_menu_theme_id)->toBeNull();
});

it('hides an inactive theme from registration and from the public menu', function (): void {
    $themeId = $this->withToken($this->adminToken)
        ->post('/api/v1/admin/qr-menu-themes', [
            'name' => 'Seasonal',
            'slug' => 'seasonal',
            'files' => [
                UploadedFile::fake()->createWithContent('theme.css', "body{}\n"),
            ],
        ])
        ->json('data.id');

    $this->tenant->update(['qr_menu_theme_id' => $themeId]);

    $this->withToken($this->adminToken)
        ->patchJson("/api/v1/admin/qr-menu-themes/{$themeId}", ['is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    $this->app['auth']->forgetGuards();

    $this->withToken($this->ownerToken)
        ->getJson('/api/v1/qr-menu-themes')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->getJson("/api/v1/qr/{$this->table->qr_token}/menu")
        ->assertOk()
        ->assertJsonPath('data.theme', null);

    $this->withToken($this->ownerToken)
        ->patchJson('/api/v1/settings', ['qr_menu_theme_id' => $themeId])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.code', 'SETTINGS_UPDATE_FAILED');
});

it('unregisters restaurants when a theme is deleted', function (): void {
    $themeId = $this->withToken($this->adminToken)
        ->post('/api/v1/admin/qr-menu-themes', [
            'name' => 'Minimal',
            'slug' => 'minimal',
            'files' => [
                UploadedFile::fake()->createWithContent('theme.css', "body{}\n"),
            ],
        ])
        ->json('data.id');

    $this->tenant->update(['qr_menu_theme_id' => $themeId]);

    $this->withToken($this->adminToken)
        ->deleteJson("/api/v1/admin/qr-menu-themes/{$themeId}")
        ->assertOk();

    expect($this->tenant->fresh()->qr_menu_theme_id)->toBeNull();
    $this->get("/api/v1/qr-themes/{$themeId}/files/theme.css")->assertNotFound();
});

it('blocks the theme catalog when the plan has no qr menu', function (): void {
    $this->tenant->update(['plan' => 'starter']);

    $this->withToken($this->ownerToken)
        ->getJson('/api/v1/qr-menu-themes')
        ->assertStatus(402)
        ->assertJsonPath('errors.0.code', 'FEATURE_NOT_AVAILABLE');
});
