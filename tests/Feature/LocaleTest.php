<?php

namespace Tests\Feature;

use App\Enums\TeamRole;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class LocaleTest extends TestCase
{
    use RefreshMongoDatabase;

    public function test_portuguese_browsers_get_the_portuguese_interface()
    {
        $response = $this->withHeader('Accept-Language', 'pt-BR,pt;q=0.9,en;q=0.8')->get(route('login'));

        $response->assertOk();
        $response->assertSee('<html lang="pt-BR"', escape: false);
        $response->assertInertia(fn (Assert $page) => $page
            ->where('locale', 'pt_BR')
            ->where('translations.Log in', 'Entrar'),
        );
    }

    public function test_the_home_page_follows_the_browser_language()
    {
        $this->withHeader('Accept-Language', 'pt-BR')->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('welcome')
                ->where('translations.Get started', 'Começar'),
            );
    }

    public function test_toasts_and_role_labels_follow_the_browser_language()
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withHeader('Accept-Language', 'pt-BR')
            ->patch(route('profile.update'), ['name' => 'Ana', 'email' => $user->email])
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Perfil atualizado.']);

        $this->assertSame('Dono', TeamRole::Owner->label());
    }

    public function test_a_language_without_a_region_matches_its_regional_translation()
    {
        $this->withHeader('Accept-Language', 'pt')->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'pt_BR'));
    }

    public function test_unsupported_and_missing_languages_fall_back_to_english()
    {
        $this->withHeader('Accept-Language', 'de-DE,de;q=0.9')->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'en')->where('translations', []));

        $this->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page->where('locale', 'en'));
    }

    public function test_validation_messages_follow_the_browser_language()
    {
        $user = User::factory()->create();

        $this->withHeader('Accept-Language', 'pt-BR')
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertSessionHasErrors(['email' => 'Essas credenciais não correspondem aos nossos registros.']);

        $this->withHeader('Accept-Language', 'pt-BR')
            ->post(route('register.store'), [])
            ->assertSessionHasErrors(['email' => 'O campo e-mail é obrigatório.']);
    }
}
