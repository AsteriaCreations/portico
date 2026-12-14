<?php

use App\Enums\Role;
use App\Models\MembershipSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Number;

uses(RefreshDatabase::class);

// End to end through the real JSON loader: a lang/es.json on disk, the
// installation's locale setting, SetLocale middleware, and the rendered panel.
beforeEach(function () {
    $this->originalLangPath = lang_path();
    $this->scratchLangPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'portico-lang-'.uniqid();
    File::makeDirectory($this->scratchLangPath);
    File::put($this->scratchLangPath.DIRECTORY_SEPARATOR.'es.json', json_encode([
        'Records' => 'Registros',
        'System' => 'Sistema',
        'Club setup' => 'Configuración del club',
        'Desk & Money' => 'Caja y dinero',
        'members' => 'miembros',
        'Categories' => 'Categorías',
        'categories' => 'categorías',
    ], JSON_UNESCAPED_UNICODE));

    app()->useLangPath($this->scratchLangPath);
    app('translator')->getLoader()->addJsonPath($this->scratchLangPath);

    $this->actingAs(User::factory()->create(['active' => true, 'role' => Role::Manager]));
});

afterEach(function () {
    app()->useLangPath($this->originalLangPath);
    File::deleteDirectory($this->scratchLangPath);
    app()->setLocale('en');
    Number::useLocale('en');
});

test('the sidebar renders translated groups and item labels for the installation locale', function () {
    MembershipSetting::current()->update(['locale' => 'es']);

    $this->get('/admin')
        ->assertSuccessful()
        ->assertSee('Registros')
        ->assertSee('Sistema')
        ->assertSee('Configuración del club')
        ->assertSee('Miembros')
        ->assertDontSee('Club setup');
});

test('the sidebar stays English when no locale is set', function () {
    $this->get('/admin')
        ->assertSuccessful()
        ->assertSee('Records')
        ->assertSee('System')
        ->assertSee('Club setup')
        ->assertDontSee('Registros');
});

test('the Club setup side menu translates its group names and catalog labels', function () {
    MembershipSetting::current()->update(['locale' => 'es']);

    $this->get('/admin/club-setup/categories')
        ->assertSuccessful()
        ->assertSee('Caja y dinero')
        ->assertSee('Categorías')
        ->assertDontSee('Desk &amp; Money', false);
});
