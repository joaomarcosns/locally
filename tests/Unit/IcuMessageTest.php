<?php

namespace Tests\Unit;

use App\Support\IcuMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IcuMessageTest extends TestCase
{
    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function validMessages(): array
    {
        return [
            'plain text' => ['Pay now', []],
            'simple variable' => ['Hello {name}', ['name']],
            'plural' => ['{count, plural, one {# item} other {# items}}', ['count']],
            'nested variable' => ['{count, plural, =0 {none} one {{who} has one} other {# for {who}}}', ['count', 'who']],
            'select' => ['{gender, select, female {she} other {they}}', ['gender']],
            'offset' => ['{n, plural, offset:1 one {a} other {b}}', ['n']],
            'formatted' => ['{price, number, ::currency/EUR} on {day, date, short}', ['price', 'day']],
            'quoted braces' => ["It's '{literal}' {x}", ['x']],
        ];
    }

    /**
     * @param  list<string>  $variables
     */
    #[DataProvider('validMessages')]
    public function test_valid_messages_list_their_variables(string $message, array $variables)
    {
        $this->assertNull(IcuMessage::error($message));
        $this->assertSame($variables, IcuMessage::arguments($message));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidMessages(): array
    {
        return [
            'unclosed variable' => ['Hi {name'],
            'stray closing brace' => ['Hi }'],
            'empty variable' => ['{}'],
            'plural without other' => ['{n, plural, one {x}}'],
            'unclosed plural option' => ['{n, plural, one {x} other {y}'],
            'missing type' => ['{n, }'],
            'invalid UTF-8 name' => ["{\xff}"],
        ];
    }

    #[DataProvider('invalidMessages')]
    public function test_invalid_messages_report_an_error(string $message)
    {
        $this->assertNotNull(IcuMessage::error($message));
    }
}
