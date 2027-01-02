<?php

namespace Tests\Unit;

use App\Support\TranslationChecks;
use PHPUnit\Framework\TestCase;

class TranslationChecksTest extends TestCase
{
    public function test_matching_texts_have_no_warnings()
    {
        $this->assertSame([], TranslationChecks::for('Pay now.', 'Pagar agora.', 20));
        $this->assertSame([], TranslationChecks::for('Pay', null, 2));
    }

    public function test_it_flags_length_whitespace_and_end_punctuation()
    {
        $this->assertSame(['too_long'], TranslationChecks::for('Pay', 'Pagar agora', 5));
        $this->assertSame(['whitespace'], TranslationChecks::for('Pay ', 'Pagar', null));
        $this->assertSame(['punctuation'], TranslationChecks::for('Done!', 'Pronto', null));
        $this->assertSame(['punctuation'], TranslationChecks::for('Done', 'Pronto.', null));
    }

    public function test_length_counts_characters_not_bytes()
    {
        $this->assertSame([], TranslationChecks::for('Pay', 'Ação', 4));
    }

    public function test_the_strictest_limit_names_every_platform_that_shares_it()
    {
        $this->assertNull(TranslationChecks::strictestLimit([]));
        $this->assertSame(['limit' => 8, 'platforms' => ['web']], TranslationChecks::strictestLimit(['ios' => 20, 'android' => 12, 'web' => 8]));
        $this->assertSame(['limit' => 8, 'platforms' => ['ios', 'web']], TranslationChecks::strictestLimit(['ios' => 8, 'android' => 12, 'web' => 8]));
    }

    public function test_exceeds_counts_code_points_and_ignores_missing_values()
    {
        $this->assertFalse(TranslationChecks::exceeds('支払う🎉', 4));
        $this->assertTrue(TranslationChecks::exceeds('支払う🎉!', 4));
        $this->assertFalse(TranslationChecks::exceeds(null, 1));
        $this->assertFalse(TranslationChecks::exceeds('long text', null));
    }

    public function test_null_or_empty_texts_have_no_structure_warnings()
    {
        $this->assertSame([], TranslationChecks::for(null, 'Pagar <b>2</b>  agora https://a.test', null));
        $this->assertSame([], TranslationChecks::for('Pay <b>2</b> now', '', null));
    }

    public function test_it_flags_missing_and_repeated_markup()
    {
        $this->assertSame(['markup'], TranslationChecks::for('Pay <b>now</b>', 'Pagar agora</b>', null));
        $this->assertSame(['markup'], TranslationChecks::for('Pay <b>now</b>', 'Pagar <b>agora</b> <b>já</b>', null));
        $this->assertSame(['markup'], TranslationChecks::for('Read **this**', 'Leia isto', null));
        $this->assertSame(['markup'], TranslationChecks::for('See [docs](/docs)', 'Veja docs', null));
    }

    public function test_balanced_and_reordered_markup_has_no_warning()
    {
        $this->assertSame([], TranslationChecks::for(
            '<b>Pay</b> with <a href="/card" title="Card">card</a>',
            'Com <a href="/cartao" title="Cartão">cartão</a>, <B>pague</B>',
            null,
        ));
        $this->assertSame([], TranslationChecks::for('Line<br>break', 'Quebra<br/>de linha', null));
        $this->assertSame([], TranslationChecks::for('Use `npm` **now**', '**Agora** use `npm`', null));
    }

    public function test_it_flags_missing_repeated_and_changed_numbers()
    {
        $this->assertSame(['numbers'], TranslationChecks::for('Up to 3 items', 'Até itens', null));
        $this->assertSame(['numbers'], TranslationChecks::for('Up to 3 items', 'Até 3 itens, 3 no máximo', null));
        $this->assertSame(['numbers'], TranslationChecks::for('Up to 3 items', 'Até 4 itens', null));
    }

    public function test_reordered_and_locale_formatted_numbers_have_no_warning()
    {
        $this->assertSame([], TranslationChecks::for('From 2 to 10', 'De 2 a 10', null));
        $this->assertSame([], TranslationChecks::for('10 of 2', '2 de 10', null));
        $this->assertSame([], TranslationChecks::for('Costs 1,000.50', 'Custa 1.000,50', null));
        $this->assertSame([], TranslationChecks::for('<h2>Title</h2>', '<h2>Título</h2>', null));
    }

    public function test_icu_variables_and_selectors_are_not_numbers_or_markup()
    {
        $this->assertSame([], TranslationChecks::for(
            '{count, plural, offset:1 =0 {No items} one {# item} other {# items}}',
            '{count, plural, offset:1 =0 {Nenhum item} one {# item} many {# itens} other {# itens}}',
            null,
        ));
        $this->assertSame([], TranslationChecks::for('{0} paid {name}', '{name} pagou {0}', null));
        $this->assertSame(['numbers'], TranslationChecks::for('Pay {amount} in 2 days', 'Pague {amount} em dias', null));
    }

    public function test_it_flags_missing_repeated_and_changed_urls()
    {
        $this->assertSame(['urls'], TranslationChecks::for('See https://a.test/help.', 'Veja a ajuda.', null));
        $this->assertSame(['urls'], TranslationChecks::for('See https://a.test', 'Veja https://b.test', null));
        $this->assertSame(['urls'], TranslationChecks::for('See https://a.test', 'Veja https://a.test e https://a.test', null));
        $this->assertSame([], TranslationChecks::for('See https://a.test/v2/help.', 'Veja https://a.test/v2/help!', null));
        $this->assertSame([], TranslationChecks::for('[Docs](https://a.test/1) or mailto:a@a.test', 'mailto:a@a.test ou [Docs](https://a.test/1)', null));
    }

    public function test_it_flags_doubled_spaces_the_base_does_not_have()
    {
        $this->assertSame(['double_space'], TranslationChecks::for('Pay now', 'Pagar  agora', null));
        $this->assertSame([], TranslationChecks::for('Pay  now', 'Pagar  agora', null));
        $this->assertSame([], TranslationChecks::for('Pay now', "Pagar\nagora", null));
    }

    public function test_warnings_combine_in_a_stable_order()
    {
        $this->assertSame(
            ['too_long', 'whitespace', 'punctuation', 'double_space', 'markup', 'numbers', 'urls'],
            TranslationChecks::for('Pay <b>2</b> at https://a.test.', ' Pagar  em  https://b.test', 10),
        );
    }
}
