-- Categorization rules with conditions (#529): a rule gives its category to the
-- transactions that match all (or any) of its conditions on the label (contains, starts
-- with, ends with, equals, does not contain), the amount in absolute value (=, <>, <, <=,
-- >, >=) and the direction (debit, credit). The rules are tried in the order of their
-- position: the first one that matches wins. Each keyword rule becomes a rule "label
-- contains" (+ "amount =" when it has an amount) with the same id, in today's order (the
-- rules with an amount first, then by id). bank_transaction_category_keyword is kept: the
-- server rewrites it with the simple rules after each change (older versions, insights).
-- Its last statement sets the comment of category_rule: a migration stopped before (tables
-- created, rules not converted yet) is run again, it does not count as applied.
-- applied-if: SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'category_rule' AND TABLE_COMMENT = 'Categorization rules with conditions'

CREATE TABLE IF NOT EXISTS `category_rule` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `position` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'Order in which the rules are tried (then id): the first matching rule wins',
  `category` tinyint(3) unsigned NOT NULL COMMENT 'Category given to the transactions matched',
  `notify` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Push to the household when a new transaction matches',
  `match_mode` enum('all','any') NOT NULL DEFAULT 'all' COMMENT 'all: every condition must match; any: at least one',
  `enabled` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0: the rule is kept but never applied',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `category_rule_position` (`position`),
  KEY `category_rule_category` (`category`),
  CONSTRAINT `fk_category_rule_category` FOREIGN KEY (`category`) REFERENCES `bank_transaction_category` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `category_rule_condition` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `rule` int(10) unsigned NOT NULL,
  `field` enum('label','amount','direction') NOT NULL COMMENT 'What is tested on the transaction',
  `operator` enum('contains','starts_with','ends_with','equals','not_contains','=','<>','<','<=','>','>=') NOT NULL,
  `value` varchar(60) NOT NULL COMMENT 'Label text in upper case, absolute amount (10.50) or direction (debit, credit)',
  PRIMARY KEY (`id`),
  KEY `category_rule_condition_rule` (`rule`),
  CONSTRAINT `fk_category_rule_condition_rule` FOREIGN KEY (`rule`) REFERENCES `category_rule` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELETE FROM `category_rule`;

INSERT INTO `category_rule` (`id`, `position`, `category`, `notify`, `match_mode`, `enabled`)
  SELECT `id`, ROW_NUMBER() OVER (ORDER BY `amount` IS NULL, `id`), `category`, `notify`, 'all', 1
  FROM `bank_transaction_category_keyword`;

INSERT INTO `category_rule_condition` (`rule`, `field`, `operator`, `value`)
  SELECT `id`, 'label', 'contains', `keyword` FROM `bank_transaction_category_keyword` ORDER BY `id`;

INSERT INTO `category_rule_condition` (`rule`, `field`, `operator`, `value`)
  SELECT `id`, 'amount', '=', `amount` FROM `bank_transaction_category_keyword` WHERE `amount` IS NOT NULL ORDER BY `id`;

ALTER TABLE `category_rule` COMMENT = 'Categorization rules with conditions';
