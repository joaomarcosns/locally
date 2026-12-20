<?php

namespace Tests\Unit;

use App\Support\TranslationMemory;
use PHPUnit\Framework\TestCase;

class TranslationMemoryTest extends TestCase
{
    public function test_similarity_ignores_case_and_counts_accents_as_one_character()
    {
        $this->assertSame(100, TranslationMemory::similarity('Your cart is empty', ' your cart is EMPTY '));
        $this->assertSame(94, TranslationMemory::similarity('Your cart is empty', 'Your cart is empty.'));
        $this->assertSame(TranslationMemory::similarity('cafe', 'cafes'), TranslationMemory::similarity('café', 'cafés'));
        $this->assertLessThan(TranslationMemory::MIN_SCORE, TranslationMemory::similarity('Your cart is empty', 'Pay now'));
    }
}
