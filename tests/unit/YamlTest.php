<?php

use Carbure\Lib\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reader of the subset of YAML of the downloaded referentials (Yaml).
 */
class YamlTest extends TestCase
{
    public function testMappingsSequencesAndScalars()
    {
        $yaml = <<<'YAML'
            # A comment
            version: 1
            ratio: 2.5
            name: plain text # comment after a value
            quoted: 'it''s # not a comment'
            double: "a\tb \"c\" \u00e9"
            empty:
            yes: true
            no: False
            none: ~
            list:
              - one
              - 2
              -
                nested: value
            same_indent:
            - a
            - b
            items:
              - id: first
                tags: [a, 'b c', "d", 3]
                amounts: [{ min: 1, max: 2.5 }, 4.99]
              - id: second
                map: {}
                seq: []
            YAML;
        $this->assertSame([
            'version' => 1,
            'ratio' => 2.5,
            'name' => 'plain text',
            'quoted' => "it's # not a comment",
            'double' => "a\tb \"c\" é",
            'empty' => null,
            'yes' => true,
            'no' => false,
            'none' => null,
            'list' => ['one', 2, ['nested' => 'value']],
            'same_indent' => ['a', 'b'],
            'items' => [
                ['id' => 'first', 'tags' => ['a', 'b c', 'd', 3], 'amounts' => [['min' => 1, 'max' => 2.5], 4.99]],
                ['id' => 'second', 'map' => [], 'seq' => []],
            ],
        ], Yaml::parse($yaml));
    }

    public function testBlockScalars()
    {
        $yaml = <<<'YAML'
            folded: >
              first line
              second line

              # not a comment
            literal: |
              one
              two
            stripped: >-
              text
            kept: |+
              text

            after: end
            YAML;
        $this->assertSame([
            'folded' => "first line second line\n# not a comment\n",
            'literal' => "one\ntwo\n",
            'stripped' => 'text',
            'kept' => "text\n\n",
            'after' => 'end',
        ], Yaml::parse($yaml));
    }

    public function testEmptyDocuments()
    {
        $this->assertNull(Yaml::parse(''));
        $this->assertNull(Yaml::parse("# only a comment\n---\n"));
        $this->assertSame(['a' => 1], Yaml::parse("---\na: 1\n"));
    }

    /**
     * The referential of ScamPrint (tests/fixtures/scamprint) is read whole
     */
    public function testTheScamPrintReferential()
    {
        $document = Yaml::parse((string)file_get_contents(__DIR__ . '/../fixtures/scamprint/bsl-fr.yaml'));
        $this->assertSame(1, $document['version']);
        $this->assertSame('^ENS( |$)', $document['entries'][0]['pattern']);
        $this->assertSame(['from' => '[_\-\.,;:/]+', 'to' => ' '], $document['normalization']['steps'][2]['replace']);
        $this->assertSame(['information' => 2, 'alert' => 4], $document['score_thresholds']);
        $this->assertStringEndsWith("([. ]).\n", $document['normalization']['domains_note']);
    }

    /**
     * @return array<string, array{string}> Documents outside the subset
     */
    public static function refused(): array
    {
        return [
            'tab' => ["a:\n\t- b"],
            'anchor' => ["a: &anchor 1"],
            'alias' => ["a: *anchor"],
            'tag' => ["a: !!str 1"],
            'unterminated string' => ["a: 'b"],
            'text after a string' => ["a: 'b' c"],
            'unclosed flow' => ["a: [1, 2"],
            'text after a flow' => ["a: [1] b"],
            'flow mapping without colon' => ["a: {b}"],
            'flow without comma' => ["a: ['b' 'c']"],
            'unknown escape' => ['a: "\q"'],
            'unexpected indentation' => ["a: 1\n  b: 2"],
            'deeper after a sequence' => ["- a\n    - b"],
            'not a key' => ["a: 1\nplain"],
            'nested sequence on one line' => ["- - a"],
            'second root' => ["- a\nb: 1"],
        ];
    }

    #[DataProvider('refused')]
    public function testRefused(string $yaml)
    {
        $this->expectException(Error::class);
        $this->expectExceptionCode(400);
        Yaml::parse($yaml);
    }
}
