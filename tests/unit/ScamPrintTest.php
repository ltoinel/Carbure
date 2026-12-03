<?php

use Carbure\Lib\ScamPrint;
use Carbure\Lib\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Labels checked against the referential of ScamPrint (ScamPrint, without the database).
 */
class ScamPrintTest extends TestCase
{
    /** @var array<string, mixed>|null The referential of the fixture, compiled */
    private static ?array $list = null;

    /** @var array<string, mixed>|null The referential of the fixture, read */
    private static ?array $document = null;

    public static function setUpBeforeClass(): void
    {
        self::$document = Yaml::parse((string)file_get_contents(__DIR__ . '/../fixtures/scamprint/bsl-fr.yaml'));
        self::$list = ScamPrint::compile(self::$document);
    }

    public function testCompile()
    {
        $list = self::$list;
        $this->assertSame(1, $list['version']);
        $this->assertSame('2026-10-15', $list['updated_at']);
        $this->assertCount(15, $list['entries']);
        $this->assertSame(['uppercase', 'strip_accents', 'replace', 'strip_prefixes', 'strip_patterns', 'collapse_spaces'],
            array_column($list['steps'], 'step'));
        $this->assertSame(['~REMB IMPOT REVENUS|DGFIP FINANCES PUBLIQUES~u'], $list['allowlist']);
        $this->assertSame(['Perceval', 'Cybermalveillance.gouv.fr', '33700', 'Signal-Arnaques'], array_column($list['resources'], 'name'));
        $this->assertArrayHasKey('remedy', $list['categories']['unauthorized_sepa_debit']);
    }

    /**
     * Every example of an entry of the referential matches this entry, on its channel
     */
    public function testEveryExampleMatchesItsEntry()
    {
        $types = ['card' => 7, 'sepa_debit' => 2, 'incoming_transfer' => 1];
        foreach (self::$document['entries'] as $entry) {
            foreach ($entry['examples'] as $example) {
                $match = ScamPrint::matchIn(self::$list, $example, $types[$entry['channel']] ?? 0, -10.0);
                $this->assertSame($entry['id'], $match['id'] ?? null, $example);
            }
        }
    }

    /**
     * @return array<string, array{string, int, float, string|null}> label, type, amount, entry matched
     */
    public static function labels(): array
    {
        return [
            'usual card payment' => ['CB BOULANGERIE PAUL 05/07', 7, -6.8, null],
            'usual direct debit' => ['PRLV SEPA EDF', 2, -50.0, null],
            'school starting with ENS' => ['ENSAM PARIS', 2, -300.0, null],
            'direct debit ENS' => ['PRELEVEMENT EUROPEEN DE ENS', 2, -600.0, 'sepa-ens'],
            'card prefix, date and card number removed' => ['CARTE X1234 05/07 KONIPAY', 7, -9.9, 'cb-konipay'],
            'domain kept for its dots' => ['HPY*F-AUTO.CO LONDON', 7, -39.9, 'cb-f-auto-co'],
            'accents removed' => ['PRÉLÈVEMENT EUROPÉEN DE ENS', 2, -600.0, 'sepa-ens'],
            'card entry not on a direct debit' => ['PRLV SEPA KONIPAY', 2, -9.9, null],
            'unknown channel: every entry' => ['KONIPAY', 0, -9.9, 'cb-konipay'],
            'entry of every channel' => ['VIR CONCICAST', 1, -49.9, 'cb-concicast'],
            'PayPal from the label' => ['PAYPAL *AM APPS LTD LUXEMBOURG', 7, -69.0, 'paypal-am-apps-ltd'],
            'allowlist' => ['REMB IMPOT REVENUS', 1, 120.0, null],
        ];
    }

    #[DataProvider('labels')]
    public function testMatchIn(string $label, int $type, float $amount, ?string $id)
    {
        $match = ScamPrint::matchIn(self::$list, $label, $type, $amount);
        $this->assertSame($id, $match['id'] ?? null);
    }

    public function testWhatAMatchTells()
    {
        $match = ScamPrint::matchIn(self::$list, 'PRLV SEPA COLLECT PLAN INT SL', 2, -5.99);
        $this->assertSame('sepa-collect-plan-int', $match['id']);
        $this->assertSame('unauthorized_sepa_debit', $match['category']);
        $this->assertSame('high', $match['confidence']);
        $this->assertStringStartsWith('De nombreux utilisateurs', $match['advice']);
        $this->assertStringStartsWith('Contestation auprès de la banque', $match['remedy']);
        $this->assertStringStartsWith('Prélèvement SEPA émis sans mandat', $match['category_text']);
        $this->assertSame(['https://www.signal-arnaques.com/scam/view/898523', 'https://www.signal-arnaques.com/scam/view/938742'], $match['sources']);
    }

    /**
     * @return array<string, array{string, int, float, list<string>}> label, type, amount, channels
     */
    public static function channels(): array
    {
        return [
            'card type' => ['SHOP', 7, -1.0, ['card']],
            'deferred card type' => ['SHOP', 12, -1.0, ['card']],
            'card label' => ['PAIEMENT PAR CARTE X1234 SHOP', 0, -1.0, ['card']],
            'direct debit type' => ['EDF', 2, -1.0, ['sepa_debit']],
            'direct debit label' => ['PRÉLÈVEMENT SEPA EDF', 0, -1.0, ['sepa_debit']],
            'transfer received' => ['VIR SALAIRE', 1, 2000.0, ['incoming_transfer']],
            'transfer sent' => ['VIR LOYER', 1, -800.0, []],
            'paypal by card' => ['CB PAYPAL *SHOP', 7, -1.0, ['card', 'paypal']],
            'unknown' => ['SHOP', 0, -1.0, []],
        ];
    }

    #[DataProvider('channels')]
    public function testChannels(string $label, int $type, float $amount, array $channels)
    {
        $this->assertSame($channels, ScamPrint::channels($label, $type, $amount));
    }

    public function testNormalize()
    {
        $steps = self::$list['steps'];
        $this->assertSame('YOUR SERVICE PLAN SL', ScamPrint::normalize('Prlv SEPA Your_Service-Plan, SL', $steps));
        // Prefix of the bank, date and final country removed
        $this->assertSame('HPY*F AUTO CO LONDON', ScamPrint::normalize('CB HPY*F-AUTO.CO LONDON 05/07 FR', $steps));
        $this->assertSame('HPY*F AUTO CO LONDON', ScamPrint::normalize('HPY*F-AUTO.CO LONDON', $steps));
        $this->assertSame('HPY*F-AUTO.CO LONDON', ScamPrint::normalize('HPY*F-AUTO.CO LONDON', $steps, true));
    }

    /**
     * Only the label entries in use, with a valid pattern and safe links, are kept
     */
    public function testCompileKeepsOnlyValidEntries()
    {
        $list = ScamPrint::compile([
            'normalization' => ['steps' => ['uppercase', 'unknown_step', ['replace' => ['from' => '(', 'to' => ' ']],
                ['strip_patterns' => ['[', 'X']], ['strip_prefixes' => 'not a list']]],
            'entries' => [
                ['id' => 'ok', 'category' => 'c', 'pattern' => 'A~B', 'channel' => 'fax', 'confidence' => 'sure',
                    'sources' => ['https://example.org/a', 'javascript:alert(1)', 'http://example.org/b c'], 'advice' => ' Text '],
                ['id' => 'heuristic', 'type' => 'heuristic', 'category' => 'c', 'pattern' => 'A'],
                ['id' => 'obsolete', 'status' => 'obsolete', 'category' => 'c', 'pattern' => 'A'],
                ['id' => 'invalid', 'category' => 'c', 'pattern' => '(A'],
                ['category' => 'c', 'pattern' => 'A'],
                'not an entry',
            ],
            'allowlist' => [['pattern' => 'SAFE'], ['pattern' => '[']],
            'categories' => ['c' => ['description' => ' Description ', 'remedy' => 42], 'd' => 'not a category'],
            'resources' => [['name' => 'Site', 'url' => 'https://example.org/'], ['name' => 'Bad', 'url' => 'ftp://example.org/'], 'x'],
        ]);
        $this->assertSame([['step' => 'uppercase'], ['step' => 'strip_patterns', 'patterns' => ['~X~u']]], $list['steps']);
        $this->assertSame([[
            'id' => 'ok', 'pattern' => '~A\~B~u', 'channel' => 'all', 'category' => 'c', 'confidence' => 'low',
            'advice' => 'Text', 'sources' => ['https://example.org/a'],
        ]], $list['entries']);
        $this->assertSame(['~SAFE~u'], $list['allowlist']);
        $this->assertSame(['c' => ['description' => 'Description']], $list['categories']);
        $this->assertSame([['name' => 'Site', 'usage' => '', 'url' => 'https://example.org/']], $list['resources']);
        $this->assertNull($list['version']);
        $this->assertNull(ScamPrint::matchIn($list, 'SAFE A~B', 0, -1.0));
        $this->assertSame('ok', ScamPrint::matchIn($list, 'a~b', 0, -1.0)['id']);
    }

    /**
     * @return array<string, array{mixed}> Documents that are not a usable referential
     */
    public static function notReferentials(): array
    {
        return [
            'scalar' => ['text'],
            'without entries' => [['version' => 1]],
            'no valid entry' => [['entries' => [['id' => 'x', 'category' => 'c', 'pattern' => '(']]]],
        ];
    }

    #[DataProvider('notReferentials')]
    public function testNotAReferential(mixed $document)
    {
        $this->expectException(Error::class);
        ScamPrint::compile($document);
    }
}
