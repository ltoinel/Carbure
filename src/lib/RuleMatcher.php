<?php

/**
 * RuleMatcher.php
 *
 * The categorization engine: the rules (Carbure\Resources\Rule) tried in their order on a
 * transaction, the first one that matches gives its category. Used everywhere a rule meets
 * a transaction (synchronization, file import, resynchronization, notifications, apply,
 * count): no SQL twin, so that a rule matches the same transactions everywhere.
 *
 * A rule: id, category, notify, match (all: every condition, any: at least one), enabled
 * (a disabled rule never matches) and its conditions {field, operator, value}:
 *   - label: contains, starts_with, ends_with, equals, not_contains. The value is stored in
 *     upper case (strtoupper: ASCII letters, accents kept) and compared with the label in
 *     upper case, accents significant, as the keyword rules always did;
 *   - amount: =, <>, <, <=, >, >= on the absolute amount, to the cent ("10.50");
 *   - direction: = debit (amount < 0) or credit (amount > 0); a zero amount is neither.
 * An unknown amount (null) matches no amount or direction condition. A rule without
 * condition never matches.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

final class RuleMatcher {

    /** Operators of a condition on the label */
    public const LABEL_OPERATORS = ['contains', 'starts_with', 'ends_with', 'equals', 'not_contains'];

    /** Operators of a condition on the absolute amount */
    public const AMOUNT_OPERATORS = ['=', '<>', '<', '<=', '>', '>='];

    /** Values of a condition on the direction (operator =) */
    public const DIRECTIONS = ['debit', 'credit'];

    /** Fields of a condition, with their operators */
    public const FIELDS = [
        'label' => self::LABEL_OPERATORS,
        'amount' => self::AMOUNT_OPERATORS,
        'direction' => ['='],
    ];

    /**
     * The enabled rules, in their order, their amounts in cents
     *
     * @var list<array<string, mixed>>
     */
    private array $rules;

    /**
     * Build the matcher of rules.
     *
     * @param list<array<string, mixed>> $rules The rules in their order (id, category, notify, match, enabled, conditions)
     */
    public function __construct(array $rules)
    {
        $enabled = array_filter($rules, fn(array $rule): bool => (int)($rule['enabled'] ?? 1) === 1);
        $this->rules = array_values(array_map(self::compile(...), $enabled));
    }

    /**
     * The enabled rules, in their order.
     *
     * @return list<array<string, mixed>> The rules
     */
    public function rules(): array
    {
        return $this->rules;
    }

    /**
     * The first rule that matches a transaction.
     *
     * @param string                $label  The label of the transaction
     * @param int|float|string|null $amount The amount of the transaction (null: unknown)
     * @return array<string, mixed>|null The rule, or null if none matches
     */
    public function first(string $label, int|float|string|null $amount): ?array
    {
        $label = strtoupper($label);
        $cents = self::cents($amount);
        foreach ($this->rules as $rule) {
            if (self::test($rule, $label, $cents)) {
                return $rule;
            }
        }
        return null;
    }

    /**
     * The category given to a transaction by the first rule that matches it.
     *
     * @param string                $label  The label of the transaction
     * @param int|float|string|null $amount The amount of the transaction (null: unknown)
     * @return int|null The category, or null if no rule matches
     */
    public function category(string $label, int|float|string|null $amount): ?int
    {
        $rule = $this->first($label, $amount);
        return $rule === null ? null : (int)$rule['category'];
    }

    /**
     * Check if one rule matches a transaction (whatever its place among the rules; a
     * disabled rule is tested too).
     *
     * @param array<string, mixed>  $rule   The rule (match, conditions)
     * @param string                $label  The label of the transaction
     * @param int|float|string|null $amount The amount of the transaction (null: unknown)
     * @return bool True if it matches
     */
    public static function matches(array $rule, string $label, int|float|string|null $amount): bool
    {
        return self::test(self::compile($rule), strtoupper($label), self::cents($amount));
    }

    /**
     * Signed amount in cents.
     *
     * @param int|float|string|null $amount The amount ("-10.50", -10.5...)
     * @return int|null The cents, or null if not a number
     */
    public static function cents(int|float|string|null $amount): ?int
    {
        return is_numeric($amount) ? (int)round((float)$amount * 100) : null;
    }

    /**
     * A rule ready to be tested: the amount of each condition in cents (absolute value).
     *
     * @param array<string, mixed> $rule The rule
     * @return array<string, mixed> The rule, its conditions with cents
     */
    private static function compile(array $rule): array
    {
        $conditions = [];
        foreach ($rule['conditions'] ?? [] as $condition) {
            $condition['cents'] = $condition['field'] === 'amount' ? abs((int)self::cents((string)$condition['value'])) : 0;
            $conditions[] = $condition;
        }
        $rule['conditions'] = $conditions;
        return $rule;
    }

    /**
     * Check a compiled rule on a transaction.
     *
     * @param array<string, mixed> $rule  The compiled rule
     * @param string               $label The label in upper case
     * @param int|null             $cents The signed amount in cents (null: unknown)
     * @return bool True if it matches
     */
    private static function test(array $rule, string $label, ?int $cents): bool
    {
        if ($rule['conditions'] === []) {
            return false;
        }
        $any = ($rule['match'] ?? 'all') === 'any';
        foreach ($rule['conditions'] as $condition) {
            if (self::condition($condition, $label, $cents) === $any) {
                return $any;
            }
        }
        return !$any;
    }

    /**
     * Check one condition on a transaction.
     *
     * @param array<string, mixed> $condition The condition (field, operator, value, cents)
     * @param string               $label     The label in upper case
     * @param int|null             $cents     The signed amount in cents (null: unknown)
     * @return bool True if it holds
     */
    private static function condition(array $condition, string $label, ?int $cents): bool
    {
        $operator = (string)$condition['operator'];
        return match ($condition['field']) {
            'label' => self::label($operator, $label, (string)$condition['value']),
            'amount' => $cents !== null && self::compare($operator, abs($cents), (int)$condition['cents']),
            'direction' => $cents !== null && $cents !== 0 && ($cents < 0 ? 'debit' : 'credit') === $condition['value'],
            default => false,
        };
    }

    /**
     * Check a condition on the label.
     *
     * @param string $operator contains, starts_with, ends_with, equals or not_contains
     * @param string $label    The label in upper case
     * @param string $value    The text of the condition (upper case)
     * @return bool True if it holds
     */
    private static function label(string $operator, string $label, string $value): bool
    {
        return match ($operator) {
            'contains' => str_contains($label, $value),
            'starts_with' => str_starts_with(ltrim($label), $value),
            'ends_with' => str_ends_with(rtrim($label), $value),
            'equals' => trim($label) === $value,
            'not_contains' => !str_contains($label, $value),
            default => false,
        };
    }

    /**
     * Compare the absolute amount of a transaction with the one of a condition.
     *
     * @param string $operator =, <>, <, <=, > or >=
     * @param int    $cents    The absolute amount of the transaction, in cents
     * @param int    $value    The amount of the condition, in cents
     * @return bool True if it holds
     */
    private static function compare(string $operator, int $cents, int $value): bool
    {
        return match ($operator) {
            '=' => $cents === $value,
            '<>' => $cents !== $value,
            '<' => $cents < $value,
            '<=' => $cents <= $value,
            '>' => $cents > $value,
            '>=' => $cents >= $value,
            default => false,
        };
    }
}
