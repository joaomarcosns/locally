<?php

namespace Tests\Unit;

use App\Support\TranslationFile;
use InvalidArgumentException;
use Tests\TestCase;

class TranslationFileTest extends TestCase
{
    private const ENTRIES = [
        'shop:cart.empty' => 'Seu carrinho está vazio',
        'shop:cart_empty' => 'Vazio',
        'checkout:button.pay' => "Pagar {amount}\n\"agora\"",
        'common:items' => '{count, plural, one {# item} other {# itens}}',
    ];

    public function test_arb_uses_dart_getter_names_and_round_trips_the_keys()
    {
        $arb = TranslationFile::render(self::ENTRIES, 'arb', 'pt-BR');
        $data = json_decode($arb, true);

        $this->assertSame('pt_BR', $data['@@locale']);
        $this->assertSame('Seu carrinho está vazio', $data['shopCartEmpty']);
        $this->assertSame('Vazio', $data['shopCartEmpty2']);
        $this->assertSame(['x-locally-key' => 'checkout:button.pay'], $data['@checkoutButtonPay']);
        $this->assertSame(self::ENTRIES, TranslationFile::parse($arb, 'arb'));

        // A hand-written ARB without Locally metadata: names become keys in the chosen namespace.
        $this->assertSame(
            ['app:title' => 'Loja', 'app:greeting' => 'Olá {name}'],
            TranslationFile::parse('{"@@locale": "pt", "title": "Loja", "greeting": "Olá {name}", "@greeting": {"placeholders": {"name": {}}}}', 'arb', 'app'),
        );
    }

    public function test_po_keeps_the_key_in_msgctxt_and_the_base_text_in_msgid()
    {
        $po = TranslationFile::render(self::ENTRIES, 'po', 'pt-BR', ['checkout:button.pay' => 'Pay {amount}']);

        $this->assertStringContainsString('"Language: pt_BR\\n"', $po);
        $this->assertStringContainsString("msgctxt \"checkout:button.pay\"\nmsgid \"Pay {amount}\"\nmsgstr \"Pagar {amount}\\n\\\"agora\\\"\"", $po);
        $this->assertSame(self::ENTRIES, TranslationFile::parse($po, 'po'));
    }

    public function test_po_reads_files_from_other_tools()
    {
        $po = <<<'PO'
        # Translator comment
        msgid ""
        msgstr ""
        "Language: pt_BR\n"

        #: src/app.js:12
        msgid "Save"
        msgstr "Salvar"

        msgctxt "menu"
        msgid "Open"
        msgstr ""
        "Abrir "
        "arquivo"

        msgid "Untranslated"
        msgstr ""

        msgid "One file"
        msgid_plural "%d files"
        msgstr[0] "Um arquivo"
        msgstr[1] "%d arquivos"
        PO;

        $this->assertSame(['ui:Save' => 'Salvar', 'ui:menu' => 'Abrir arquivo'], TranslationFile::parse($po, 'po', 'ui'));

        $this->expectException(InvalidArgumentException::class);
        TranslationFile::parse("msgid \"a\"\nnot po", 'po');
    }
}
