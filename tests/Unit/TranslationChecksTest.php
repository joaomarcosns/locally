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
}
