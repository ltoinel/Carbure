<?php

/**
 * Yaml.php
 *
 * Reader of the subset of YAML of the referentials Carbure downloads (ScamPrint): block
 * mappings and sequences by indentation (spaces), flow sequences [a, b] and mappings
 * {k: v} on one line, single and double quoted strings, plain scalars (null, booleans,
 * integers, floats, strings), folded (>) and literal (|) block scalars, comments. Anything
 * else (anchors, aliases, tags, several documents, a plain or quoted scalar on several
 * lines, tabs) is refused with an Error, never guessed: the API has no YAML library.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

use Error;

final class Yaml {

    /** A key and its value: "key: value", "key:" (the key plain or quoted) */
    private const KEY = '/^("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\']|\'\')*\'|[^\s\'"\[\]{},#&*!|>%@`-][^#]*?|-[^\s#]*?)[ \t]*:(?:[ \t]+(.*))?$/';

    /** Header of a block scalar: style, then chomping */
    private const BLOCK_SCALAR = '/^([>|])([-+]?)$/';

    /** Escapes of a double-quoted string */
    private const ESCAPES = ['\\' => '\\', '"' => '"', '/' => '/', 'n' => "\n", 't' => "\t", 'r' => "\r", '0' => "\0", ' ' => ' '];

    /** @var list<string> The lines of the document */
    private array $lines;

    /** Index of the next line to read */
    private int $pos = 0;

    /**
     * Read a document.
     *
     * @param string $yaml The document
     * @return mixed Its value: an array for a mapping or a sequence, a scalar, null if empty
     * @throws Error If the document is outside the supported subset (400)
     */
    public static function parse(string $yaml): mixed
    {
        $reader = new self(preg_split('/\r\n|\r|\n/', $yaml) ?: []);
        return $reader->document();
    }

    /**
     * @param list<string> $lines The lines of the document
     */
    private function __construct(array $lines)
    {
        $this->lines = $lines;
    }

    /**
     * The value of the whole document.
     *
     * @return mixed
     */
    private function document(): mixed
    {
        $first = $this->peek();
        if ($first !== null && $first['text'] === '---') {
            $this->pos++;
            $first = $this->peek();
        }
        if ($first === null) {
            return null;
        }
        $value = $this->block($first['indent']);
        $rest = $this->peek();
        if ($rest !== null) {
            throw self::error($rest['line'], 'unexpected content');
        }
        return $value;
    }

    /**
     * The next line with content (blank and comment lines skipped, its comment removed),
     * without reading it.
     *
     * @return array{indent: int, text: string, line: int}|null Null at the end of the document
     */
    private function peek(): ?array
    {
        for ($count = count($this->lines); $this->pos < $count; $this->pos++) {
            $line = $this->lines[$this->pos];
            $text = rtrim(self::stripComment($line));
            if (trim($text) === '') {
                continue;
            }
            $indent = strspn($line, ' ');
            if (($line[$indent] ?? '') === "\t") {
                throw self::error($this->pos + 1, 'tab in the indentation');
            }
            return ['indent' => $indent, 'text' => substr($text, $indent), 'line' => $this->pos + 1];
        }
        return null;
    }

    /**
     * A block (mapping or sequence) whose lines start at this indentation.
     *
     * @param int $indent The indentation
     * @return array<mixed>
     */
    private function block(int $indent): array
    {
        $next = $this->peek();
        if ($next !== null && self::isItem($next['text'])) {
            return $this->sequence($indent);
        }
        return $this->mapping($indent);
    }

    /**
     * A block sequence: its "- item" lines at this indentation.
     *
     * @param int $indent The indentation of the dashes
     * @return list<mixed>
     */
    private function sequence(int $indent): array
    {
        $items = [];
        while (($next = $this->peek()) !== null && $next['indent'] === $indent && self::isItem($next['text'])) {
            $this->pos++;
            $rest = ltrim(substr($next['text'], 1), ' ');
            // The content of the item starts at this column (a mapping goes on below it)
            $column = $indent + strlen($next['text']) - strlen($rest);
            $items[] = $this->item($rest, $column, $indent);
        }
        $this->checkEnd($indent);
        return $items;
    }

    /**
     * The value of an item of a sequence.
     *
     * @param string $rest   What follows the dash
     * @param int    $column The column of $rest
     * @param int    $indent The indentation of the dash
     * @return mixed
     */
    private function item(string $rest, int $column, int $indent): mixed
    {
        if ($rest === '') {
            return $this->nested($indent);
        }
        if (self::isItem($rest)) {
            throw self::error($this->pos, 'nested sequence on one line');
        }
        if (preg_match(self::KEY, $rest)) {
            return $this->mapping($column, $rest);
        }
        return $this->value($rest, $indent);
    }

    /**
     * A block mapping: its "key: value" lines at this indentation.
     *
     * @param int         $indent The indentation of the keys
     * @param string|null $first  Its first line, already read (an item "- key: value")
     * @return array<string, mixed>
     */
    private function mapping(int $indent, ?string $first = null): array
    {
        $map = [];
        $text = $first ?? $this->nextKey($indent);
        while ($text !== null) {
            if (!preg_match(self::KEY, $text, $match)) {
                throw self::error($this->pos, 'expected "key: value"');
            }
            $key = (string)self::scalar($match[1]);
            $rest = $match[2] ?? '';
            $map[$key] = $rest === '' ? $this->nested($indent, true) : $this->value($rest, $indent);
            $text = $this->nextKey($indent);
        }
        return $map;
    }

    /**
     * Read the next key of a mapping at this indentation.
     *
     * @param int $indent The indentation of the keys
     * @return string|null The line, null when the mapping ends
     */
    private function nextKey(int $indent): ?string
    {
        $next = $this->peek();
        if ($next === null || $next['indent'] < $indent || ($next['indent'] === $indent && self::isItem($next['text']))) {
            return null;
        }
        if ($next['indent'] > $indent) {
            throw self::error($next['line'], 'unexpected indentation');
        }
        $this->pos++;
        return $next['text'];
    }

    /**
     * The value of a key or an item given on the next lines: a more indented block, a
     * sequence at the same indentation as the key, or null.
     *
     * @param int  $indent   The indentation of the key or the dash
     * @param bool $sameItem Whether a sequence at the same indentation belongs to the key
     * @return array<mixed>|null
     */
    private function nested(int $indent, bool $sameItem = false): ?array
    {
        $next = $this->peek();
        if ($next !== null && $next['indent'] > $indent) {
            return $this->block($next['indent']);
        }
        if ($sameItem && $next !== null && $next['indent'] === $indent && self::isItem($next['text'])) {
            return $this->sequence($indent);
        }
        return null;
    }

    /**
     * After a block, no line may be more indented than it.
     *
     * @param int $indent The indentation of the block
     * @return void
     */
    private function checkEnd(int $indent): void
    {
        $next = $this->peek();
        if ($next !== null && $next['indent'] > $indent) {
            throw self::error($next['line'], 'unexpected indentation');
        }
    }

    /**
     * A value given on the line of its key or its dash.
     *
     * @param string $text   The value
     * @param int    $indent The indentation of the key or the dash
     * @return mixed
     */
    private function value(string $text, int $indent): mixed
    {
        if (preg_match(self::BLOCK_SCALAR, $text, $match)) {
            return $this->blockScalar($indent, $match[1], $match[2]);
        }
        if ($text[0] === '[' || $text[0] === '{') {
            $offset = 0;
            $value = self::flow($text, $offset);
            if (trim(substr($text, $offset)) !== '') {
                throw self::error($this->pos, 'content after a flow collection');
            }
            return $value;
        }
        return self::scalar($text, $this->pos);
    }

    /**
     * A block scalar: the following lines more indented than its key.
     *
     * @param int    $indent   The indentation of the key
     * @param string $style    ">" (folded: lines joined by spaces) or "|" (literal)
     * @param string $chomping "" (one final line break), "-" (none) or "+" (all)
     * @return string
     */
    private function blockScalar(int $indent, string $style, string $chomping): string
    {
        $lines = $this->blockLines($indent);
        $text = $style === '|' ? implode("\n", $lines) : self::fold($lines);
        $trimmed = rtrim($text, "\n");
        if ($chomping === '+') {
            return $text . "\n";
        }
        return $chomping === '-' || $trimmed === '' ? $trimmed : $trimmed . "\n";
    }

    /**
     * The lines of a block scalar, without their indentation (comments are content).
     *
     * @param int $indent The indentation of the key
     * @return list<string>
     */
    private function blockLines(int $indent): array
    {
        $lines = [];
        $blockIndent = null;
        for ($count = count($this->lines); $this->pos < $count; $this->pos++) {
            $line = rtrim($this->lines[$this->pos]);
            $lineIndent = strspn($line, ' ');
            if ($line !== '' && ($lineIndent <= $indent || ($blockIndent !== null && $lineIndent < $blockIndent))) {
                break;
            }
            $blockIndent ??= $line !== '' ? $lineIndent : null;
            $lines[] = (string)substr($line, (int)$blockIndent);
        }
        // Blank lines at the end belong to the chomping, not to the text
        while ($lines && end($lines) === '') {
            array_pop($lines);
            $lines[] = '';
            break;
        }
        return $lines;
    }

    /**
     * Fold the lines of a folded block scalar: a line break becomes a space, an empty line
     * a line break.
     *
     * @param list<string> $lines The lines
     * @return string
     */
    private static function fold(array $lines): string
    {
        $text = '';
        $previous = null;
        foreach ($lines as $line) {
            if ($line === '') {
                $text .= "\n";
            } elseif ($previous !== null && $previous !== '') {
                $text .= ' ' . $line;
            } else {
                $text .= $line;
            }
            $previous = $line;
        }
        return $text;
    }

    /**
     * A flow collection or scalar, from this offset of the text.
     *
     * @param string $text    The text
     * @param int    $offset  The offset, moved after the value
     * @param string $closing The characters that end a plain scalar
     * @return mixed
     */
    private static function flow(string $text, int &$offset, string $closing = ',]}'): mixed
    {
        $offset += strspn($text, ' ', $offset);
        $char = $text[$offset] ?? '';
        if ($char === '[') {
            return self::flowSequence($text, $offset);
        }
        if ($char === '{') {
            return self::flowMapping($text, $offset);
        }
        if ($char === '"' || $char === "'") {
            $end = self::quoteEnd($text, $offset);
            $value = self::scalar(substr($text, $offset, $end - $offset));
            $offset = $end;
            return $value;
        }
        $length = strcspn($text, $closing, $offset);
        $value = self::scalar(trim(substr($text, $offset, $length)));
        $offset += $length;
        return $value;
    }

    /**
     * A flow sequence [a, b].
     *
     * @param string $text   The text
     * @param int    $offset The offset of "[", moved after "]"
     * @return list<mixed>
     */
    private static function flowSequence(string $text, int &$offset): array
    {
        $items = [];
        $offset++;
        while (!self::flowEnd($text, $offset, ']')) {
            $items[] = self::flow($text, $offset);
            self::flowSeparator($text, $offset, ']');
        }
        return $items;
    }

    /**
     * A flow mapping {a: 1, b: 2}.
     *
     * @param string $text   The text
     * @param int    $offset The offset of "{", moved after "}"
     * @return array<string, mixed>
     */
    private static function flowMapping(string $text, int &$offset): array
    {
        $map = [];
        $offset++;
        while (!self::flowEnd($text, $offset, '}')) {
            $key = (string)self::flow($text, $offset, ':,}');
            if (($text[$offset] ?? '') !== ':') {
                throw new Error("YAML: expected \":\" after the key \"$key\"", 400);
            }
            $offset++;
            $map[$key] = self::flow($text, $offset);
            self::flowSeparator($text, $offset, '}');
        }
        return $map;
    }

    /**
     * Whether a flow collection ends here (its closing character is read).
     *
     * @param string $text    The text
     * @param int    $offset  The offset, moved after the closing character
     * @param string $closing "]" or "}"
     * @return bool
     */
    private static function flowEnd(string $text, int &$offset, string $closing): bool
    {
        $offset += strspn($text, ' ', $offset);
        if ($offset >= strlen($text)) {
            throw new Error("YAML: \"$closing\" missing", 400);
        }
        if ($text[$offset] === $closing) {
            $offset++;
            return true;
        }
        return false;
    }

    /**
     * Read the comma after an element of a flow collection (none before its end).
     *
     * @param string $text    The text
     * @param int    $offset  The offset
     * @param string $closing "]" or "}"
     * @return void
     */
    private static function flowSeparator(string $text, int &$offset, string $closing): void
    {
        $offset += strspn($text, ' ', $offset);
        $char = $text[$offset] ?? '';
        if ($char === ',') {
            $offset++;
        } elseif ($char !== $closing) {
            throw new Error("YAML: expected \",\" or \"$closing\"", 400);
        }
    }

    /**
     * The offset after a quoted string.
     *
     * @param string $text   The text
     * @param int    $offset The offset of the opening quote
     * @return int
     */
    private static function quoteEnd(string $text, int $offset): int
    {
        $quote = $text[$offset];
        $pattern = $quote === "'" ? "/'(?:[^']|'')*'/A" : '/"(?:[^"\\\\]|\\\\.)*"/A';
        if (!preg_match($pattern, $text, $match, 0, $offset)) {
            throw new Error("YAML: unterminated string", 400);
        }
        return $offset + strlen($match[0]);
    }

    /**
     * The value of a scalar: a quoted string, or a plain scalar (null, boolean, number or string).
     *
     * @param string   $text The scalar, trimmed
     * @param int|null $line Its line (errors)
     * @return mixed
     */
    private static function scalar(string $text, ?int $line = null): mixed
    {
        $first = $text[0] ?? '';
        if ($first === "'" || $first === '"') {
            if (self::quoteEnd($text, 0) !== strlen($text)) {
                throw self::error($line, 'content after a quoted string');
            }
            return $first === "'" ? str_replace("''", "'", substr($text, 1, -1)) : self::unescape(substr($text, 1, -1));
        }
        if (preg_match('/^[&*!|>%@`]/', $text)) {
            throw self::error($line, "unsupported \"$first\"");
        }
        return self::plain($text);
    }

    /**
     * The value of a plain scalar.
     *
     * @param string $text The scalar, trimmed
     * @return mixed
     */
    private static function plain(string $text): mixed
    {
        $lower = strtolower($text);
        $constants = ['' => null, '~' => null, 'null' => null, 'true' => true, 'false' => false];
        if (array_key_exists($lower, $constants)) {
            return $constants[$lower];
        }
        if (preg_match('/^[-+]?[0-9]+$/', $text)) {
            return (int)$text;
        }
        if (preg_match('/^[-+]?([0-9]+\.[0-9]*|\.[0-9]+)([eE][-+]?[0-9]+)?$/', $text)) {
            return (float)$text;
        }
        return $text;
    }

    /**
     * The content of a double-quoted string, its escapes replaced.
     *
     * @param string $text The content, without the quotes
     * @return string
     */
    private static function unescape(string $text): string
    {
        return (string)preg_replace_callback('/\\\\(x[0-9a-fA-F]{2}|u[0-9a-fA-F]{4}|.)/', function (array $match): string {
            $escape = $match[1];
            if (strlen($escape) > 1) {
                return mb_chr((int)hexdec(substr($escape, 1)), 'UTF-8') ?: '';
            }
            if (!isset(self::ESCAPES[$escape])) {
                throw new Error("YAML: unknown escape \"\\$escape\"", 400);
            }
            return self::ESCAPES[$escape];
        }, $text);
    }

    /**
     * A line without its comment ("#" at the start or after a space, outside the quotes).
     *
     * @param string $line The line
     * @return string
     */
    private static function stripComment(string $line): string
    {
        if (!str_contains($line, '#')) {
            return $line;
        }
        // Quoted strings, or a comment: the first comment outside a string ends the line
        $stripped = preg_replace('/^((?:[^\'"#]|\'(?:[^\']|\'\')*\'|"(?:[^"\\\\]|\\\\.)*"|(?<=\S)#)*?)(?:(?<!\S)#.*)$/', '$1', $line);
        return $stripped ?? $line;
    }

    /**
     * Whether a line is an item of a block sequence.
     *
     * @param string $text The line, without its indentation
     * @return bool
     */
    private static function isItem(string $text): bool
    {
        return $text === '-' || str_starts_with($text, '- ');
    }

    /**
     * An error at a line of the document.
     *
     * @param int|null $line    The line (1 = first)
     * @param string   $message What is wrong
     * @return Error
     */
    private static function error(?int $line, string $message): Error
    {
        return new Error('YAML' . ($line !== null ? " line $line" : '') . ": $message", 400);
    }
}
