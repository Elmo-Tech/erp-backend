<?php

namespace Tests\Feature\Agent;

use App\Modules\Agent\Support\ArabicNameMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ArabicNameMatcherTest extends TestCase
{
    #[DataProvider('normalizationCases')]
    public function test_general_normalization_rules(string $input, string $expected): void
    {
        $this->assertSame($expected, ArabicNameMatcher::normalizeArabic($input));
        $this->assertSame($expected, ArabicNameMatcher::normalizeArabic($expected));
    }

    public static function normalizationCases(): array
    {
        return [
            'alef variants' => ['أحمد إيمان آمال ٱبتسام', 'احمد ايمان امال ابتسام'],
            'decomposed alef hamza' => ["ا\u{0654}حمد ا\u{0655}يمان ا\u{0653}مال", 'احمد ايمان امال'],
            'vowels and shadda' => ['مُحَمَّدٌ عَبْدُ اللَّهِ', 'محمد عبد الله'],
            'additional Arabic marks' => ["ب\u{0610}س\u{0670}م\u{06D6} ن\u{08F0}ور", 'بسم نور'],
            'extended Arabic combining marks' => ["س\u{0898}ل\u{08CA}م\u{10EFD}", 'سلم'],
            'tatweel' => ['مــريــم يـوسـف', 'مريم يوسف'],
            'presentation forms and ligatures' => ['ﻣﺤﻤﺪ ﻻ ﷲ', 'محمد لا الله'],
            'unicode whitespace' => ["\u{00A0}سارة\u{2003}\u{202F}أحمد\t\r\nعلي\u{3000}", 'سارة احمد علي'],
            'Latin case and width' => ['  SARAH ＡＨＭＥＤ  ', 'sarah ahmed'],
            'Latin accents survive' => ['ÉLODIE JOSÉ', 'élodie josé'],
            'standalone and seated hamza survive' => ['وفاء رؤى رائد مؤمن شؤون', 'وفاء رؤى رائد مؤمن شؤون'],
            'decomposed seated hamza survives' => ["رو\u{0654}ى راي\u{0654}د", 'رؤى رائد'],
            'taa marbuta and haa stay distinct' => ['فاطمة فاطمه هبة هبه', 'فاطمة فاطمه هبة هبه'],
            'alef maqsura and ya stay distinct' => ['هدى هدي يحيى يحيي', 'هدى هدي يحيى يحيي'],
            'numbers and punctuation survive' => ['عميل 123 ١٢٣ ۱۲۳ - / #', 'عميل 123 ١٢٣ ۱۲۳ - / #'],
            'other unmodified names' => ['زينب خديجة عثمان نجلاء طارق دينا', 'زينب خديجة عثمان نجلاء طارق دينا'],
            'empty input' => ['', ''],
            'only whitespace and vowels' => [" \t\u{2003}َـُ ", ''],
        ];
    }

    #[DataProvider('suggestionCases')]
    public function test_conservative_unicode_suggestions(string $query, string $candidate, ?int $distance): void
    {
        $this->assertSame($distance, ArabicNameMatcher::suggestionDistance($query, $candidate));
    }

    public static function suggestionCases(): array
    {
        return [
            'normalized equality' => ['أَحْمَـد', 'احمد', 0],
            'decomposed equality' => ["ا\u{0654}حمد", 'أحمد', 0],
            'seated hamza canonical equality' => ["رو\u{0654}ى", 'رؤى', 0],
            'presentation equality' => ['ﻣﺤﻤﺪ', 'مُحَمَّد', 0],
            'taa marbuta substitution' => ['فاطمه', 'فاطمة', 1],
            'another taa marbuta substitution' => ['خديجه', 'خديجة', 1],
            'maqsura substitution' => ['يحيي', 'يحيى', 1],
            'short maqsura substitution' => ['هدي', 'هدى', 1],
            'seated hamza is not silently removed' => ['مومن', 'مؤمن', 1],
            'standalone hamza is not silently removed' => ['وفا', 'وفاء', 1],
            'one Unicode substitution not two bytes' => ['سليم', 'كليم', 1],
            'one insertion' => ['احمد', 'احامد', 1],
            'one deletion' => ['سلمى', 'سلى', 1],
            'Latin typo and lowercase' => ['SARAH', 'sara', 1],
            'short transposition is two edits' => ['احمد', 'امحد', null],
            'seven characters allow one edit' => ['abcdefg', 'abcxefg', 1],
            'seven characters reject two edits' => ['abcdefg', 'abcxyfg', null],
            'eight characters allow two edits' => ['abcdefgh', 'abcxyfgh', 2],
            'fourteen characters allow two edits' => ['abcdefghijklmn', 'abcdxyghijklmn', 2],
            'fourteen characters reject three edits' => ['abcdefghijklmn', 'abcdxyz hijklmn', null],
            'fifteen characters allow three edits' => ['abcdefghijklmno', 'abcdxyzhijklmno', 3],
            'fifteen characters reject four edits' => ['abcdefghijklmno', 'abcdwxyzijklmno', null],
            'Arabic multi-edit name' => ['عبدالرحمن', 'عبدلرحمان', 2],
            'single name within longer candidate' => ['فاطمه', 'فاطمة أحمد', 1],
            'middle window within longer candidate' => ['خديجه', 'الدكتورة خديجة محمود', 1],
            'two-word typo window' => ['احمد محمود', 'السيد أحمد محموت حسن', 1],
            'adjacent windows only' => ['احمد محمود', 'احمد طارق محمود', null],
            'joined compound name' => ['عبدالرحمن', 'عبد الرحمن', 1],
            'split compound name' => ['عبد الرحمن', 'عبدالرحمن', 1],
            'joined compound within candidate' => ['عبدالرحمن', 'السيد عبد الرحمن محمود', 1],
            'split compound within candidate' => ['عبد الرحمن', 'السيد عبدالرحمن محمود', 1],
            'full query cannot fall back to first name' => ['محمد ابراهيم', 'محمد حسن', null],
            'long shared first word cannot swallow surname' => ['عبدالرحمنمحمد بن', 'عبدالرحمنمحمد علي', null],
            'full query cannot fall back to surname' => ['بن عبدالرحمنمحمد', 'علي عبدالرحمنمحمد', null],
            'unrelated Arabic names' => ['سليمان', 'خديجة', null],
            'unrelated long terms' => ['المؤسسةالدوليةللتجارة', 'عبدالرحمنمحمدابراهيم', null],
            'unrelated Latin terms' => ['internationalization', 'telecommunications', null],
            'empty query' => ['', 'أحمد', null],
            'empty candidate' => ['أحمد', '', null],
            'one character' => ['م', 'محمد', null],
            'two characters' => ['مي', 'مي', null],
            'vowels and tatweel only' => ['َُــ', 'أحمد', null],
            'numeric noise' => ['12345', '12345', null],
            'Arabic numeric noise' => ['١٢٣٤٥', '١٢٣٤٥', null],
            'punctuation noise' => ['---', '---', null],
            'mixed noise' => ['a!!', 'a!!', null],
        ];
    }

    public function test_suggestion_only_spellings_never_become_normalized_equality(): void
    {
        foreach ([['فاطمه', 'فاطمة'], ['هدي', 'هدى'], ['يحيي', 'يحيى'], ['مومن', 'مؤمن'], ['وفا', 'وفاء']] as [$query, $candidate]) {
            $this->assertNotSame(ArabicNameMatcher::normalizeArabic($query), ArabicNameMatcher::normalizeArabic($candidate));
            $this->assertSame(1, ArabicNameMatcher::suggestionDistance($query, $candidate));
        }
    }

    public function test_source_strings_are_never_changed(): void
    {
        $query = '  فَاطـمه  ';
        $candidate = 'فاطمة أحمد ١٢٣';
        $originalQuery = $query;
        $originalCandidate = $candidate;

        $this->assertSame('فاطمه', ArabicNameMatcher::normalizeArabic($query));
        $this->assertSame(1, ArabicNameMatcher::suggestionDistance($query, $candidate));
        $this->assertSame($originalQuery, $query);
        $this->assertSame($originalCandidate, $candidate);
    }

    public function test_large_and_repetitive_inputs_abstain_with_bounded_work(): void
    {
        $started = hrtime(true);
        $this->assertNull(ArabicNameMatcher::suggestionDistance(str_repeat('م', 100000), 'محمد'));
        $this->assertNull(ArabicNameMatcher::suggestionDistance('محمد', str_repeat('م', 100000)));
        $this->assertNull(ArabicNameMatcher::suggestionDistance(str_repeat('a', 257), str_repeat('a', 257)));
        $this->assertNull(ArabicNameMatcher::suggestionDistance('محمد', str_repeat('م', 4097)));

        for ($i = 0; $i < 100; $i++) {
            $this->assertNull(ArabicNameMatcher::suggestionDistance(str_repeat('a', 256), str_repeat('b', 4096)));
            $this->assertNull(ArabicNameMatcher::suggestionDistance('عبدالرحمن', str_repeat('سعيد ', 800)));
            $this->assertNull(ArabicNameMatcher::suggestionDistance(str_repeat('a ', 127).'a', str_repeat('b ', 2047).'b'));
        }

        // Deliberately generous: catches accidental unbounded quadratic/byte-based matching.
        $this->assertLessThan(5.0, (hrtime(true) - $started) / 1_000_000_000);
    }
}
