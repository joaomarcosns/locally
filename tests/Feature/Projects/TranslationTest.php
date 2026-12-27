<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Ai\AiClient;
use App\Audit\Actor;
use App\Enums\TeamRole;
use App\Http\Controllers\Translations\TranslationController;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

class TranslationTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->project = app(CreateProject::class)->handle(
            $this->owner->currentTeam, 'Checkout', 'en', ['pt-BR', 'es'], Actor::user($this->owner),
        );
    }

    /** @return array{current_team: string, project: string} */
    private function params(): array
    {
        return ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug];
    }

    private function addKey(string $key = 'button.pay', ?string $value = 'Pay {amount} now', ?User $as = null): TranslationKey
    {
        $this->actingAs($as ?? $this->owner)
            ->post(route('keys.store', $this->params()), ['key' => $key, 'value' => $value])
            ->assertSessionHasNoErrors();

        return TranslationKey::where('key', $key)->sole();
    }

    private function save(TranslationKey $key, string $locale, string $value, ?int $version, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->put(
            route('translations.update', [...$this->params(), 'key' => $key->id, 'locale' => $locale]),
            ['value' => $value, 'version' => $version],
        );
    }

    public function test_a_new_key_gets_the_default_namespace_and_an_approved_base_text()
    {
        $key = $this->addKey();

        $this->assertSame('common', $key->namespace);
        $this->assertSame(['value' => 'Pay {amount} now', 'state' => 'approved', 'version' => 1], array_intersect_key($key->translation('en'), array_flip(['value', 'state', 'version'])));

        $event = AuditEvent::where('action', 'key.created')->sole();
        $this->assertSame('common:button.pay', $event->subject['label']);
        $this->assertSame('Pay {amount} now', $event->changes['base_value']['after']);
    }

    public function test_keys_are_unique_per_namespace_and_follow_the_naming_rules()
    {
        $this->addKey();

        $this->actingAs($this->owner)->post(route('keys.store', $this->params()), ['key' => 'button.pay'])
            ->assertSessionHasErrors('key');
        $this->actingAs($this->owner)->post(route('keys.store', $this->params()), ['namespace' => 'checkout', 'key' => 'button.pay'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post(route('keys.store', $this->params()), ['namespace' => 'Check Out', 'key' => 'has space'])
            ->assertSessionHasErrors(['namespace', 'key']);
    }

    public function test_a_new_key_can_carry_target_translations_as_drafts()
    {
        $this->actingAs($this->owner)->post(route('keys.store', $this->params()), [
            'key' => 'button.pay',
            'value' => 'Pay {amount} now',
            'translations' => ['pt-BR' => 'Pagar {amount} agora', 'es' => null],
        ])->assertSessionHasNoErrors();

        $key = TranslationKey::where('key', 'button.pay')->sole();
        $this->assertSame('draft', $key->translation('pt-BR')['state']);
        $this->assertSame('Pagar {amount} agora', $key->translation('pt-BR')['value']);
        $this->assertNull($key->translation('es'));

        $event = AuditEvent::where('action', 'translation.updated')->sole();
        $this->assertSame('pt-BR', $event->subject['locale']);
        $this->assertSame('draft', $event->changes['state']['after']);
    }

    public function test_new_key_translations_must_be_valid_icu_in_a_target_language()
    {
        $this->actingAs($this->owner)->post(route('keys.store', $this->params()), [
            'key' => 'button.pay', 'value' => 'Pay', 'translations' => ['pt-BR' => 'Pagar {amount'],
        ])->assertSessionHasErrors('translations.pt-BR');

        $this->actingAs($this->owner)->post(route('keys.store', $this->params()), [
            'key' => 'button.pay', 'value' => 'Pay', 'translations' => ['fr' => 'Payer', 'en' => 'Pay'],
        ])->assertSessionHasErrors('translations');

        $this->assertSame(0, TranslationKey::count());
        $this->assertSame(0, AuditEvent::where('action', 'like', 'key.%')->count());
    }

    public function test_suggestions_need_an_api_key()
    {
        config(['services.anthropic.key' => null]);

        $this->actingAs($this->owner)->get(route('projects.show', $this->params()))
            ->assertInertia(fn (Assert $page) => $page->where('canSuggest', false));
        $this->actingAs($this->owner)->postJson(route('keys.suggest', $this->params()), ['value' => 'Pay', 'locales' => ['pt-BR']])
            ->assertNotFound();
    }

    public function test_suggestions_keep_only_valid_icu_for_project_targets()
    {
        config(['services.anthropic.key' => 'test-key']);
        $this->mock(AiClient::class, function ($mock) {
            $mock->shouldReceive('json')
                ->withArgs(fn ($provider, string $system, string $prompt, array $fields) => $fields === ['pt-BR', 'es'] && str_contains($prompt, 'checkout:button.pay'))
                ->andReturn('{"pt-BR": "Pagar {amount} agora", "es": "Pagar {amount"}');
        });

        $this->actingAs($this->owner)
            ->postJson(route('keys.suggest', $this->params()), [
                'namespace' => 'checkout', 'key' => 'button.pay', 'value' => 'Pay {amount} now', 'locales' => ['pt-BR', 'es', 'fr', 'en'],
            ])
            ->assertOk()
            ->assertExactJson(['translations' => ['pt-BR' => 'Pagar {amount} agora']]);

        $this->assertSame(0, TranslationKey::count());
    }

    public function test_members_translate_and_the_save_becomes_a_draft()
    {
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);
        $key = $this->addKey(as: $member);

        $this->save($key, 'pt-BR', 'Pagar {amount} agora', null, $member)->assertSessionHasNoErrors();

        $translation = $key->fresh()->translation('pt-BR');
        $this->assertSame('draft', $translation['state']);
        $this->assertSame(1, $translation['version']);
        $this->assertSame($member->id, $translation['updated_by']);

        $event = AuditEvent::where('action', 'translation.updated')->sole();
        $this->assertSame('pt-BR', $event->subject['locale']);
        $this->assertSame(['before' => null, 'after' => 'Pagar {amount} agora'], $event->changes['value']);
    }

    public function test_broken_icu_is_rejected_and_nothing_is_saved()
    {
        $key = $this->addKey();

        $this->save($key, 'pt-BR', 'Pagar {amount agora', null)->assertSessionHasErrors('value');
        $this->actingAs($this->owner)->post(route('keys.store', $this->params()), ['key' => 'x', 'value' => '{n, plural, one {#}}'])
            ->assertSessionHasErrors('value');

        $this->assertNull($key->fresh()->translation('pt-BR'));
    }

    public function test_a_stale_version_is_a_conflict()
    {
        $key = $this->addKey();
        $this->save($key, 'pt-BR', 'Primeiro', null)->assertSessionHasNoErrors();

        // Someone else created it first: the second "new" translation must not overwrite it.
        $this->save($key, 'pt-BR', 'Segundo', null)->assertSessionHasErrors('version');
        $this->save($key, 'pt-BR', 'Terceiro', 2)->assertSessionHasErrors('version');
        $this->assertSame('Primeiro', $key->fresh()->translation('pt-BR')['value']);

        $this->save($key, 'pt-BR', 'Segundo', 1)->assertSessionHasNoErrors();
        $this->assertSame(2, $key->fresh()->translation('pt-BR')['version']);
    }

    public function test_changing_the_base_text_outdates_approved_translations()
    {
        $key = $this->addKey();
        $this->save($key, 'pt-BR', 'Pagar {amount}', null)->assertSessionHasNoErrors();
        $this->save($key, 'es', 'Pagar {amount} ya', null)->assertSessionHasNoErrors();
        // Approval arrives in the review phase; set it directly here.
        TranslationKey::where('_id', $key->id)->update(['translations.pt-BR.state' => 'approved']);

        $this->save($key, 'en', 'Pay {amount}', 1)->assertSessionHasNoErrors();

        $key = $key->fresh();
        $this->assertSame('outdated', $key->translation('pt-BR')['state']);
        $this->assertSame(2, $key->translation('pt-BR')['version']);
        $this->assertSame('draft', $key->translation('es')['state']);
        $this->assertSame(['before' => 'approved', 'after' => 'outdated'], AuditEvent::where('action', 'translation.state_changed')->sole()->changes['state']);
    }

    public function test_locales_outside_the_project_are_rejected()
    {
        $key = $this->addKey();

        $this->save($key, 'de', 'Jetzt zahlen', null)->assertSessionHasErrors('value');
    }

    public function test_the_editor_lists_keys_with_variable_warnings_and_filters()
    {
        $pay = $this->addKey();
        $this->addKey('button.cancel', 'Cancel');
        $this->save($pay, 'pt-BR', 'Pagar {valor}', null);

        $this->actingAs($this->owner)->get(route('projects.show', [...$this->params(), 'locale' => 'pt-BR']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('projects/show')
                ->where('targetLocale', 'pt-BR')
                ->has('keys.data', 2)
                ->where('keys.data.1.key', 'button.pay')
                ->where('keys.data.1.missing_variables', ['amount'])
                ->where('keys.data.1.unknown_variables', ['valor'])
                ->where('canDeleteKeys', true));

        $this->actingAs($this->owner)->get(route('projects.show', [...$this->params(), 'locale' => 'pt-BR', 'state' => 'missing']))
            ->assertInertia(fn (Assert $page) => $page->has('keys.data', 1)->where('keys.data.0.key', 'button.cancel'));

        $this->actingAs($this->owner)->get(route('projects.show', [...$this->params(), 'search' => 'PAGAR', 'locale' => 'pt-BR']))
            ->assertInertia(fn (Assert $page) => $page->has('keys.data', 1)->where('keys.data.0.key', 'button.pay'));
    }

    public function test_only_owners_and_admins_delete_keys_and_the_event_keeps_the_text()
    {
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);
        $key = $this->addKey();
        $url = route('keys.destroy', [...$this->params(), 'key' => $key->id]);

        $this->actingAs($member)->delete($url)->assertForbidden();
        $this->actingAs($this->owner)->delete($url)->assertSessionHasNoErrors();

        $this->assertNull($key->fresh());
        $event = AuditEvent::where('action', 'key.deleted')->sole();
        $this->assertSame('Pay {amount} now', $event->changes['translations']['before']['en']['value']);
    }

    public function test_owners_set_a_max_length_and_the_editor_warns_about_it()
    {
        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);
        $key = $this->addKey('button.pay', 'Pay.');
        $this->save($key, 'pt-BR', 'Pagar agora', null);
        $url = route('keys.update', [...$this->params(), 'key' => $key->id]);
        $body = ['description' => 'Payment button.', 'max_length' => 8, 'version' => 1];

        $this->actingAs($member)->patch($url, $body)->assertForbidden();
        $this->actingAs($this->owner)->patch($url, $body)->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->patch($url, $body)->assertSessionHasErrors('version');

        $key = $key->fresh();
        $this->assertSame([8, 'Payment button.', 2], [$key->max_length, $key->description, $key->version]);
        $event = AuditEvent::where('action', 'key.updated')->sole();
        $this->assertSame(['before' => null, 'after' => 8], $event->changes['max_length']);
        $this->assertSame(2, $event->subject_version);

        $this->actingAs($this->owner)->get(route('projects.show', [...$this->params(), 'locale' => 'pt-BR']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('keys.data.0.max_length', 8)
                ->where('keys.data.0.checks', ['too_long', 'punctuation']));
    }

    public function test_structure_warnings_do_not_block_saving_and_reach_the_editor()
    {
        $key = $this->addKey('help.link', 'Read <b>the guide</b> at https://a.test in 2 minutes.');

        $this->save($key, 'pt-BR', 'Leia  o guia</b> em https://b.test.', null)->assertSessionHasNoErrors();

        $this->assertSame('Leia  o guia</b> em https://b.test.', $key->fresh()->translation('pt-BR')['value']);
        $this->actingAs($this->owner)->get(route('projects.show', [...$this->params(), 'locale' => 'pt-BR']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('keys.data.0.checks', ['double_space', 'markup', 'numbers', 'urls']));
    }

    public function test_owners_tag_keys_and_the_editor_filters_by_tag()
    {
        $pay = $this->addKey();
        $this->addKey('button.cancel', 'Cancel');

        $this->actingAs($this->owner)->patch(route('keys.update', [...$this->params(), 'key' => $pay->id]), ['tags' => ['mobile', 'Bad tag'], 'version' => 1])
            ->assertSessionHasErrors('tags.1');
        $this->actingAs($this->owner)->patch(route('keys.update', [...$this->params(), 'key' => $pay->id]), ['tags' => ['mobile', 'mobile'], 'version' => 1])
            ->assertSessionHasNoErrors();
        $this->assertSame(['mobile'], $pay->fresh()->tags);

        $this->actingAs($this->owner)->get(route('projects.show', [...$this->params(), 'tag' => 'mobile']))
            ->assertInertia(fn (Assert $page) => $page->has('keys.data', 1)->where('keys.data.0.tags', ['mobile'])->where('filters.tag', 'mobile'));
    }

    public function test_a_deleted_key_is_restored_from_the_activity_log_with_its_history()
    {
        $key = $this->addKey();
        $this->save($key, 'pt-BR', 'Pagar {amount} agora', null);
        $this->actingAs($this->owner)->delete(route('keys.destroy', [...$this->params(), 'key' => $key->id]));
        $deletion = AuditEvent::where('action', 'key.deleted')->sole();
        $url = route('keys.restore', [...$this->params(), 'event' => $deletion->id]);

        $member = User::factory()->create();
        $this->owner->currentTeam->addMember($member, TeamRole::Member);
        $this->actingAs($member)->post($url)->assertForbidden();

        $this->actingAs($this->owner)->post($url)->assertSessionHasNoErrors();
        $restored = TranslationKey::where('key', 'button.pay')->sole();
        $this->assertSame($key->id, $restored->id);
        $this->assertSame(['Pagar {amount} agora', 'draft'], [$restored->translation('pt-BR')['value'], $restored->translation('pt-BR')['state']]);
        $this->assertSame(1, AuditEvent::where('action', 'key.restored')->where('subject.id', $key->id)->count());

        // A second restore finds the key in place and changes nothing.
        $this->actingAs($this->owner)->post($url);
        $this->assertSame(1, AuditEvent::where('action', 'key.restored')->count());
    }

    public function test_keys_of_other_projects_are_not_reachable()
    {
        $key = $this->addKey();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->put(route('translations.update', ['current_team' => $stranger->currentTeam->slug, 'project' => $this->project->slug, 'key' => $key->id, 'locale' => 'pt-BR']), ['value' => 'x', 'version' => null])
            ->assertNotFound();
    }

    /** Keys inserted directly: the same key names in several namespaces, enough for several editor pages. */
    private function seedKeys(int $perNamespace, array $namespaces = ['billing', 'checkout', 'common']): void
    {
        foreach ($namespaces as $namespace) {
            for ($i = 0; $i < $perNamespace; $i++) {
                TranslationKey::create([
                    'project_id' => $this->project->id,
                    'namespace' => $namespace,
                    'key' => sprintf('item.%03d', $i),
                    'translations' => ['en' => ['value' => "Item $i", 'state' => 'approved', 'version' => 1, 'updated_by' => null]],
                    'version' => 1,
                ]);
            }
        }
    }

    /** @return array{data: list<array<string, mixed>>, total: int, next_cursor: string|null, prev_cursor: string|null} */
    private function editorPage(array $query = []): array
    {
        return $this->actingAs($this->owner)->get(route('projects.show', [...$this->params(), ...$query]))
            ->assertOk()
            ->viewData('page')['props']['keys'];
    }

    public function test_the_editor_walks_every_key_once_across_cursor_pages_with_duplicate_key_names()
    {
        $this->seedKeys(90);
        $expected = TranslationKey::orderBy('namespace')->orderBy('key')->get()->map(fn ($key) => $key->namespace.':'.$key->key)->all();

        $seen = [];
        $pages = [];
        $cursor = null;
        do {
            $page = $this->editorPage(array_filter(['after' => $cursor]));
            $this->assertLessThanOrEqual(TranslationController::PAGE_SIZE, count($page['data']));
            $this->assertSame(270, $page['total']);
            $pages[] = $page;
            array_push($seen, ...array_map(fn ($row) => $row['namespace'].':'.$row['key'], $page['data']));
            $cursor = $page['next_cursor'];
        } while ($cursor !== null);

        // No gaps, no repeats, in namespace then key order, across three pages.
        $this->assertCount(3, $pages);
        $this->assertSame($expected, $seen);
        $this->assertNull($pages[0]['prev_cursor']);

        // Walking back from the last page returns the same pages.
        $back = $this->editorPage(['before' => $pages[2]['prev_cursor']]);
        $this->assertSame(array_column($pages[1]['data'], 'id'), array_column($back['data'], 'id'));
        $first = $this->editorPage(['before' => $back['prev_cursor']]);
        $this->assertSame(array_column($pages[0]['data'], 'id'), array_column($first['data'], 'id'));
        $this->assertNull($first['prev_cursor']);
    }

    public function test_a_key_added_behind_the_cursor_does_not_repeat_rows_on_the_next_page()
    {
        $this->seedKeys(60, ['checkout', 'common']);
        $page1 = $this->editorPage();

        $this->seedKeys(1, ['aaa']);
        $page2 = $this->editorPage(['after' => $page1['next_cursor']]);

        $this->assertSame([], array_intersect(array_column($page1['data'], 'id'), array_column($page2['data'], 'id')));
        $this->assertCount(20, $page2['data']);
        $this->assertSame('common:item.059', end($page2['data'])['namespace'].':'.end($page2['data'])['key']);
    }

    public function test_the_namespace_filter_narrows_the_list_and_an_unknown_one_or_bad_cursor_is_ignored()
    {
        $this->seedKeys(3);

        $this->actingAs($this->owner)->get(route('projects.show', [...$this->params(), 'namespace' => 'checkout']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('namespaces', ['billing', 'checkout', 'common'])
                ->where('filters.namespace', 'checkout')
                ->where('keys.total', 3)
                ->has('keys.data', 3)
                ->where('keys.data.0.namespace', 'checkout')
                ->where('keys.data.2.namespace', 'checkout'));

        $this->actingAs($this->owner)->get(route('projects.show', [...$this->params(), 'namespace' => 'nope', 'after' => 'not-a-cursor']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.namespace', null)
                ->where('keys.total', 9)
                ->where('keys.prev_cursor', null)
                ->where('keys.data.0.namespace', 'billing'));
    }
}
