<?php
/**
 * Unit tests of the multiple-choice rule (decisions D184 and D187): which field types take several values, and the column
 * type a field with several values must have. No database, no network:
 *
 *     php tests/fields/unit/run.php
 */

declare(strict_types=1);

error_reporting(E_ALL);

define('IN_MYBB', 1);

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'MyShowcase\\')) {
        $file = dirname(__DIR__, 3) . '/Upload/inc/plugins/myshowcase/src/' . str_replace('\\', '/', substr($class, 11)) . '.php';

        if (is_file($file)) {
            require_once $file;
        }
    }
});

use MyShowcase\Util\MultipleChoiceUtil;

$failures = 0;
$passes = 0;

$check = static function (bool $ok, string $name) use (&$failures, &$passes): void {
    if ($ok) {
        $passes++;
    } else {
        $failures++;
        echo "FAIL {$name}\n";
    }
};

// D184: checkbox is always multi-valued; select only with the flag; radio and the others never.
$check(MultipleChoiceUtil::isMultiple('checkbox', 0) === true, 'checkbox with flag 0 takes several values');
$check(MultipleChoiceUtil::isMultiple('checkbox', 1) === true, 'checkbox with flag 1 takes several values');
$check(MultipleChoiceUtil::isMultiple('select', 1) === true, 'select with flag 1 takes several values');
$check(MultipleChoiceUtil::isMultiple('select', '1') === true, 'select with the flag as a string 1 takes several values');
$check(MultipleChoiceUtil::isMultiple('select', 0) === false, 'select with flag 0 takes one value');
$check(MultipleChoiceUtil::isMultiple('radio', 1) === false, 'radio ignores the flag (D131)');
$check(MultipleChoiceUtil::isMultiple('text', 1) === false, 'text ignores the flag (D131)');
$check(MultipleChoiceUtil::isMultiple('select2_users', 1) === true, 'select2_users with flag 1 takes several values');
$check(MultipleChoiceUtil::isMultiple('select2_users', 0) === false, 'select2_users with flag 0 takes one value');
$check(MultipleChoiceUtil::columnTypeFits('select2_users', 1, 'text') === true, 'select2_users multi fits text column');
$check(MultipleChoiceUtil::columnTypeFits('select2_users', 0, 'int') === true, 'single select2_users keeps int column');

// D197: a file field takes several files when its flag is 1; the cap is one constant (10)
$check(MultipleChoiceUtil::isMultiple('file', 1) === true, 'a file field with flag 1 takes several files');
$check(MultipleChoiceUtil::isMultiple('file', 0) === false, 'a file field with flag 0 takes one file');
$check(MultipleChoiceUtil::MAX_FILES === 10, 'the cap of files per field is 10');
// D187: a field with several values is text; any other type is refused as typed.
$check(MultipleChoiceUtil::columnTypeFits('checkbox', 0, 'text') === true, 'checkbox as text fits');
$check(MultipleChoiceUtil::columnTypeFits('checkbox', 0, 'TEXT') === true, 'the type name is compared without case');
$check(MultipleChoiceUtil::columnTypeFits('checkbox', 0, 'int') === false, 'checkbox as int is refused');
$check(MultipleChoiceUtil::columnTypeFits('checkbox', 0, 'varchar') === false, 'checkbox as varchar is refused');
$check(MultipleChoiceUtil::columnTypeFits('select', 1, 'int') === false, 'select with several values as int is refused');
$check(MultipleChoiceUtil::columnTypeFits('select', 1, 'text') === true, 'select with several values as text fits');
$check(MultipleChoiceUtil::columnTypeFits('select', 0, 'int') === true, 'a single select keeps its int column');
$check(MultipleChoiceUtil::columnTypeFits('radio', 1, 'int') === true, 'a radio keeps its int column whatever the flag');

// D61 and the cache rule: the cache is the value ids joined by ',' in order; a value id never holds the delimiter.
$check(MyShowcase\Repository\FieldValuesRepository::cacheOf(['1', '3']) === '1,3', 'the cache joins the value ids with the delimiter');
$check(MyShowcase\Repository\FieldValuesRepository::cacheOf([]) === '', 'an empty list has an empty cache');
$check(MyShowcase\Repository\FieldValuesRepository::valuesOfCache('1,3') === ['1', '3'], 'the cache is read back in its order');
$check(MyShowcase\Repository\FieldValuesRepository::valuesOfCache('') === [], 'an empty cache is no value');
$check(MyShowcase\Repository\FieldValuesRepository::valuesOfCache(MyShowcase\Repository\FieldValuesRepository::cacheOf(['12', '7', '40'])) === ['12', '7', '40'], 'a round trip keeps the order of the list');

// display_order: submission order (1-based) drives card sort when any row is non-zero; else option display_order.
$sorted = MyShowcase\Repository\FieldValuesRepository::sortFieldDataIdsForDisplay([
    ['field_data_id' => 10, 'display_order' => 2, 'option_display_order' => 1],
    ['field_data_id' => 20, 'display_order' => 1, 'option_display_order' => 5],
]);
$check($sorted === ['20', '10'], 'non-zero field_values display_order sorts ascending');

$sortedZero = MyShowcase\Repository\FieldValuesRepository::sortFieldDataIdsForDisplay([
    ['field_data_id' => 30, 'display_order' => 0, 'option_display_order' => 3],
    ['field_data_id' => 40, 'display_order' => 0, 'option_display_order' => 1],
]);
$check($sortedZero === ['40', '30'], 'all-zero display_order falls back to option display_order');

$sortedUsers = MyShowcase\Repository\FieldValuesRepository::sortFieldDataIdsForDisplay([
    ['value_id' => '2', 'display_order' => 2, 'option_display_order' => 0],
    ['value_id' => '1', 'display_order' => 1, 'option_display_order' => 0],
]);
$check($sortedUsers === ['1', '2'], 'user ids without field_data use value_id and submission display_order');

// Submission A,B,C with option display order B,A,C: cache B,A,C; display_order rows keep submission 1,2,3.
$aligned = MyShowcase\Repository\FieldValuesRepository::alignMultiValueSaveRows([
    ['value_id' => 'vidA', 'submission_order' => 1, 'option_display_order' => 2, 'field_data_id' => 101],
    ['value_id' => 'vidB', 'submission_order' => 2, 'option_display_order' => 1, 'field_data_id' => 102],
    ['value_id' => 'vidC', 'submission_order' => 3, 'option_display_order' => 3, 'field_data_id' => 103],
]);
$check($aligned['cache'] === 'vidB,vidA,vidC', 'multi-value cache column stays in option order');
$check($aligned['value_ids'] === ['vidB', 'vidA', 'vidC'], 'replace value_ids follow option order');
$check($aligned['display_orders'] === [2, 1, 3], 'display_order values keep 1-based submission order');

echo "{$passes} passed, {$failures} failed\n";
exit($failures ? 1 : 0);
