<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\CreateProject;
use App\Actions\Projects\UpdateProject;
use App\Actions\Translations\CreateKey;
use App\Audit\Actor;
use App\Http\Controllers\Translations\TranslationController;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\TranslationKey;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Tests\RefreshMongoDatabase;
use Tests\TestCase;

/**
 * Editor search (RF-06): a native MongoDB text index on key, description and the texts of the project's languages,
 * ranked by score with ID tie-breaks and filter-bound cursors.
 */
class EditorSearchTest extends TestCase
{
    use RefreshMongoDatabase;

    private User $owner;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->project = app(CreateProject::class)->handle(
            $this->owner->currentTeam, 'Checkout', 'en', ['pt-BR', 'es', 'fr'], Actor::user($this->owner),
        );
    }

    /**
     * @param  array<string, string>  $targets
     * @param  list<string>  $tags
     */
    private function key(string $key, ?string $base = null, array $targets = [], ?string $description = null, string $namespace = 'common', array $tags = [], ?Project $project = null): TranslationKey
    {
        return app(CreateKey::class)->handle($project ?? $this->project, $namespace, $key, $description, $base, Actor::user($this->owner), $targets, tags: $tags);
    }

    /** @return array{data: list<array<string, mixed>>, total: int, next_cursor: string|null, prev_cursor: string|null} */
    private function search(string $search, array $query = []): array
    {
        return $this->actingAs($this->owner)
            ->get(route('projects.show', ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug, 'search' => $search, ...$query]))
            ->assertOk()
            ->viewData('page')['props']['keys'];
    }

    /** @return list<string> */
    private function labels(array $page): array
    {
        return array_map(fn (array $row) => $row['namespace'].':'.$row['key'], $page['data']);
    }

    public function test_matches_in_three_locales_and_a_description_are_found()
    {
        $this->key('in.base', 'Golden harbor');
        $this->key('in.portuguese', 'Port', ['pt-BR' => 'Porto harbor dourado']);
        $this->key('in.spanish', 'Port', ['es' => 'Puerto harbor']);
        $this->key('in.description', 'Port', description: 'Label near the harbor map');
        $this->key('unrelated', 'Nothing here', ['fr' => 'Rien']);

        $page = $this->search('HARBOR');

        $this->assertSame(4, $page['total']);
        $this->assertEqualsCanonicalizing(['common:in.base', 'common:in.portuguese', 'common:in.spanish', 'common:in.description'], $this->labels($page));
    }

    public function test_a_key_name_match_ranks_above_a_description_match_above_a_text_match()
    {
        $this->key('copy.text', 'The sunrise is near');
        $this->key('copy.description', 'Hello', description: 'Shown at sunrise');
        $this->key('sunrise.title', 'Hello');

        $this->assertSame(['common:sunrise.title', 'common:copy.description', 'common:copy.text'], $this->labels($this->search('sunrise')));
    }

    public function test_tied_scores_walk_every_key_once_in_id_order_across_pages_and_back()
    {
        $count = TranslationController::PAGE_SIZE + 5;
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $ids[] = $this->key(sprintf('row.%03d', $i), 'zebra crossing')->id;
        }

        $this->key('other', 'Elephant');
        sort($ids);

        $first = $this->search('zebra');
        $this->assertSame($count, $first['total']);
        $this->assertCount(TranslationController::PAGE_SIZE, $first['data']);
        $this->assertNull($first['prev_cursor']);

        $second = $this->search('zebra', ['after' => $first['next_cursor']]);
        $this->assertCount(5, $second['data']);
        $this->assertNull($second['next_cursor']);

        $this->assertSame($ids, array_column([...$first['data'], ...$second['data']], 'id'));

        $back = $this->search('zebra', ['before' => $second['prev_cursor']]);
        $this->assertSame(array_column($first['data'], 'id'), array_column($back['data'], 'id'));
        $this->assertNull($back['prev_cursor']);
    }

    public function test_higher_scores_lead_the_first_page_and_lower_ones_continue_on_the_next()
    {
        $texts = [];

        for ($i = 0; $i < TranslationController::PAGE_SIZE; $i++) {
            $texts[] = $this->key(sprintf('row.%03d', $i), 'zebra crossing')->id;
        }

        $this->key('zebra.title', 'Hello');
        $this->key('copy', 'Hello', description: 'zebra stripes');
        sort($texts);

        $first = $this->search('zebra');
        $this->assertSame(TranslationController::PAGE_SIZE + 2, $first['total']);
        $this->assertSame(['common:zebra.title', 'common:copy'], array_slice($this->labels($first), 0, 2));

        $second = $this->search('zebra', ['after' => $first['next_cursor']]);
        $this->assertNull($second['next_cursor']);
        $this->assertSame($texts, array_slice(array_column([...$first['data'], ...$second['data']], 'id'), 2));
    }

    public function test_a_cursor_from_other_filters_or_a_broken_one_starts_at_the_first_page()
    {
        for ($i = 0; $i < TranslationController::PAGE_SIZE + 1; $i++) {
            $this->key("row.$i", 'zebra lion');
        }

        $first = $this->search('zebra');
        $lion = $this->search('lion', ['after' => $first['next_cursor']]);

        $this->assertNull($lion['prev_cursor']);
        $this->assertCount(TranslationController::PAGE_SIZE, $lion['data']);
        $this->assertNull($this->search('zebra', ['after' => 'not-a-cursor'])['prev_cursor']);
        // An editor-order cursor is not a search cursor either.
        $this->assertNull($this->search('zebra', ['after' => TranslationKey::first()->cursor()])['prev_cursor']);
    }

    public function test_search_intersects_with_the_tag_namespace_and_state_filters()
    {
        $this->key('match', 'Pay now', ['pt-BR' => 'Pagar'], namespace: 'checkout', tags: ['button']);
        $this->key('other.tag', 'Pay now', ['pt-BR' => 'Pagar'], namespace: 'checkout', tags: ['title']);
        $this->key('other.namespace', 'Pay now', ['pt-BR' => 'Pagar'], namespace: 'profile', tags: ['button']);
        $this->key('other.state', 'Pay now', namespace: 'checkout', tags: ['button']);
        $this->key('no.match', 'Cancel', ['pt-BR' => 'Cancelar'], namespace: 'checkout', tags: ['button']);

        $page = $this->search('pay', ['locale' => 'pt-BR', 'tag' => 'button', 'namespace' => 'checkout', 'state' => 'draft']);
        $this->assertSame(['checkout:match'], $this->labels($page));
        $this->assertSame(1, $page['total']);

        $missing = $this->search('pay', ['locale' => 'pt-BR', 'tag' => 'button', 'namespace' => 'checkout', 'state' => 'missing']);
        $this->assertSame(['checkout:other.state'], $this->labels($missing));
    }

    public function test_keys_of_other_projects_and_teams_are_never_found()
    {
        $this->key('mine', 'Pineapple');
        $sibling = app(CreateProject::class)->handle($this->owner->currentTeam, 'Other', 'en', ['pt-BR'], Actor::user($this->owner));
        $this->key('sibling', 'Pineapple', project: $sibling);
        $stranger = User::factory()->create();
        $foreign = app(CreateProject::class)->handle($stranger->currentTeam, 'Checkout', 'en', ['pt-BR'], Actor::user($stranger));
        app(CreateKey::class)->handle($foreign, 'common', 'foreign', 'Pineapple pineapple', 'Pineapple', Actor::user($stranger));

        $page = $this->search('pineapple');

        $this->assertSame(['common:mine'], $this->labels($page));
        $this->assertSame(1, $page['total']);
    }

    public function test_texts_of_a_removed_language_are_not_found_until_it_comes_back()
    {
        $this->key('greeting', 'Hello', ['fr' => 'Bonjour chouette']);
        $this->assertSame(1, $this->search('chouette')['total']);

        $update = fn (array $locales) => app(UpdateProject::class)->handle(
            $this->project->fresh(), 'Checkout', 'en', $locales, false, $this->project->fresh()->version, Actor::user($this->owner),
        );

        $update(['en', 'pt-BR', 'es']);
        $page = $this->search('chouette');
        $this->assertSame(0, $page['total']);
        $this->assertSame([], $page['data']);
        $this->assertSame(['Hello'], TranslationKey::sole()->search_values);

        $update(['en', 'pt-BR', 'es', 'fr']);
        $this->assertSame(1, $this->search('chouette')['total']);
    }

    public function test_only_the_key_description_and_language_texts_are_searched()
    {
        $key = $this->key('plain', 'Hello', ['pt-BR' => 'Olá'], namespace: 'approved', tags: ['draft']);

        // State, tag, namespace and author ID live in the document too, but are not searchable.
        foreach (['draft', 'approved', $this->owner->id] as $term) {
            $this->assertSame(0, $this->search($term)['total'], $term);
        }

        $this->assertEqualsCanonicalizing(['Hello', 'Olá'], $key->fresh()->search_values);
    }

    public function test_an_empty_or_blank_query_lists_every_key_in_editor_order()
    {
        $this->key('b.key', 'Bee');
        $this->key('a.key', 'Ant');

        foreach (['', '   '] as $blank) {
            $response = $this->actingAs($this->owner)->get(route('projects.show', [
                'current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug, 'search' => $blank,
            ]));

            $this->assertSame('', $response->viewData('page')['props']['filters']['search']);
            $this->assertSame(['common:a.key', 'common:b.key'], $this->labels($response->viewData('page')['props']['keys']));
        }
    }

    public function test_edits_imports_deletes_and_restores_keep_the_index_current()
    {
        $params = ['current_team' => $this->owner->currentTeam->slug, 'project' => $this->project->slug];
        $key = $this->key('button.pay', 'Pay');

        $this->actingAs($this->owner)->put(route('translations.update', [...$params, 'key' => $key->id, 'locale' => 'es']), ['value' => 'Pagar ahora', 'version' => null])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $this->search('ahora')['total']);

        $this->actingAs($this->owner)->put(route('translations.update', [...$params, 'key' => $key->id, 'locale' => 'es']), ['value' => 'Pagar ya', 'version' => 1])
            ->assertSessionHasNoErrors();
        $this->assertSame(0, $this->search('ahora')['total']);
        $this->assertSame(1, $this->search('ya')['total']);

        // A reviewer's corrected text replaces the old one in the index.
        $this->actingAs($this->owner)->post(route('translations.approve', [...$params, 'key' => $key->id, 'locale' => 'es']), ['value' => 'Pagar enseguida', 'version' => 2])
            ->assertSessionHasNoErrors();
        $this->assertSame(0, $this->search('ya')['total']);
        $this->assertSame(1, $this->search('enseguida')['total']);

        $this->actingAs($this->owner)->patch(route('keys.update', [...$params, 'key' => $key->id]), ['description' => 'Checkout button', 'version' => 1])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $this->search('checkout')['total']);

        $this->actingAs($this->owner)->post(route('imports.store', $params), [
            'file' => UploadedFile::fake()->createWithContent('fr.json', (string) json_encode(['common' => ['button.pay' => 'Payer maintenant', 'title' => 'Caisse']])),
            'locale' => 'fr',
            'format' => 'json',
            'mode' => 'add_missing',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['common:button.pay'], $this->labels($this->search('maintenant')));
        $this->assertSame(['common:title'], $this->labels($this->search('caisse')));

        $this->actingAs($this->owner)->delete(route('keys.destroy', [...$params, 'key' => $key->id]))->assertSessionHasNoErrors();
        $this->assertSame(0, $this->search('maintenant')['total']);

        $event = AuditEvent::where('action', 'key.deleted')->sole();
        $this->actingAs($this->owner)->post(route('keys.restore', [...$params, 'event' => $event->id]))->assertSessionHasNoErrors();
        $this->assertSame(['common:button.pay'], $this->labels($this->search('maintenant')));
    }

    public function test_the_migration_backfills_search_texts_on_existing_keys()
    {
        TranslationKey::raw(fn ($collection) => $collection->insertOne([
            'project_id' => $this->project->id,
            'namespace' => 'common',
            'key' => 'legacy.key',
            'description' => null,
            'tags' => [],
            'translations' => [
                'en' => ['value' => 'Old greeting', 'state' => 'approved', 'version' => 1, 'updated_by' => null],
                'es' => ['value' => 'Saludo antiguo', 'state' => 'draft', 'version' => 1, 'updated_by' => null],
                'de' => ['value' => 'Alter Gruss', 'state' => 'draft', 'version' => 1, 'updated_by' => null],
            ],
            'version' => 1,
        ]));
        $this->assertSame(0, $this->search('antiguo')['total']);

        (require database_path('migrations/2026_12_27_000002_index_translation_keys_for_search.php'))->up();

        $this->assertSame(['common:legacy.key'], $this->labels($this->search('antiguo')));
        // German is not a project language, so its text is not indexed.
        $this->assertSame(0, $this->search('gruss')['total']);
        $this->assertSame(['Old greeting', 'Saludo antiguo'], TranslationKey::sole()->search_values);
    }
}
