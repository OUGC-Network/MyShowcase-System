<?php

declare(strict_types=1);

namespace MyShowcase\Service;

use MyShowcase\Util\MultipleChoiceUtil;
use MyShowcase\Entity\CustomFieldEntity;
use MyShowcase\Entity\EntryEntity;
use MyShowcase\Enum\FieldDefaultTypes;
use MyShowcase\Enum\FieldHtmlTypes;
use MyShowcase\Showcase;
use MyShowcase\Util\ExternalFileException;
use MyShowcase\Util\ExternalFileLimits;
use MyShowcase\Util\ExternalUrl;
use MyShowcase\Util\ImportSettings;
use MyShowcase\Util\StringUtil;
use MyShowcase\Util\UuidUtil;
use MyShowcase\Util\XmlFile;
use MyShowcase\Util\XmlFileException;
use RuntimeException;
use Throwable;

use function MyShowcase\Plugin\Functions\collectionGet;
use function MyShowcase\Plugin\Functions\fieldDataGet;

/**
 * Imports the entries of an export file into the showcase (design doc, section 6 and decisions T1 to T7, T20 to T27).
 *
 * The order is fixed: parse, structural checks (ImportFileCheck), then for every entry, in file order, the same calls
 * the forum create form makes (generateEntry(), validateSet(), validateEntry()). Only when every entry passed, and the user
 * is within the entry limit for all of them together, are the entries written: one transaction (ImportTransaction), each
 * entry through validationEntryInsert() (the same insert, slug and hooks as a form post), and one import log row.
 *
 * Every entry is created as the importing user, with the status the form would give that user (newEntryStatus()).
 * Nothing but the subject, the message and the fillable fields of the file is read: allowedEntryInput() takes what the
 * form takes, and the rest comes from the server.
 */
class EntriesImporter
{
    /** type_id of the import rows of myshowcase_logs (0 entry, 1 comment, 2 attachment). */
    public const LOG_TYPE_IMPORT = 3;

    public function __construct(private readonly Showcase $showcase)
    {
    }

    /**
     * The fields the importing user may use in a file: their keys (every field of the collection, file fields included)
     * and the ones they may fill.
     *
     * @return array{known_keys: string[], fillable_keys: string[], file_keys: string[], option_keys: string[], list_keys: string[]}
     */
    public function keys(): array
    {
        $known = [];
        $fillable = [];
        $files = [];
        $options = [];
        $lists = [];

        foreach ($this->showcase->custom_fields_collection as $field) {
            $known[] = $field->field_key;

            if (in_array($field->html_type, EntriesExporter::OPTION_HTML_TYPES, true)) {
                $options[] = $field->field_key;
            }

            // A multiple-choice field takes an ordered list of value_ids in a file (decision D182).
            if (MultipleChoiceUtil::isMultiple((string)$field->html_type, $field->allow_multiple_values)) {
                $lists[] = $field->field_key;
            }

            // A file field the user may not fill is known but not fillable, so a file that names it is refused.
            if (!$field->canFill()) {
                continue;
            }

            if ($field->html_type === FieldHtmlTypes::File) {
                $files[] = $field->field_key;
            } else {
                $fillable[] = $field->field_key;
            }
        }

        return ['known_keys' => $known, 'fillable_keys' => $fillable, 'file_keys' => $files, 'option_keys' => $options, 'list_keys' => $lists];
    }

    /**
     * @param string $xml_text the content of the uploaded file, already checked by ImportUpload
     */
    public function run(string $xml_text, XmlFile $xml_file, string $file_name, bool $validate_only = false): ImportReport
    {
        $showcase_name = (string)$this->showcase->showcase->name;

        try {
            $data = $xml_file->read($xml_text);
        } catch (XmlFileException $exception) {
            return ImportReport::refused($file_name, $showcase_name, [[
                'code' => $this->parseCode($exception),
                'args' => [$exception->xml_line],
            ]]);
        }

        $keys = $this->keys();

        $collection_name = $this->collectionName();

        $warnings = ImportFileCheck::warnings($data, ['collection_name' => $collection_name]);

        $problems = ImportFileCheck::problems($data, [
            'route_identifier' => (string)$this->showcase->showcase->route_identifier,
            'collection_name' => $collection_name,
            'known_keys' => $keys['known_keys'],
            'fillable_keys' => $keys['fillable_keys'],
            'file_keys' => $keys['file_keys'],
            'option_keys' => $keys['option_keys'],
            'list_keys' => $keys['list_keys'],
            'maximum_entries' => (new EntriesExporter($this->showcase))->maximumEntries(),
            'subject_enabled' => (bool)$this->showcase->showcase->entries_enable_subject,
            'message_enabled' => (bool)$this->showcase->showcase->entries_enable_message,
            'external_files' => ImportSettings::externalFilesEnabled(),
        ]);

        if ($problems !== []) {
            return ImportReport::refused($file_name, $showcase_name, $problems, $warnings);
        }

        $manager = $this->showcase->entries_manager;

        $entries = $data['entries'];

        $count = count($entries);

        // The limits of the files of the whole import, checked before any download (section 5.8.5).
        $file_count = $this->fileValueCount($entries, $keys['file_keys']);

        $time_budget = ExternalFileLimits::timeBudget();

        if ($file_count > 0 && $file_count > ExternalFileLimits::MAX_FILES) {
            return ImportReport::refused($file_name, $showcase_name, [[
                'code' => 'too_many_files',
                'args' => [$file_count, ExternalFileLimits::MAX_FILES],
            ]], $warnings);
        }

        if ($file_count > 0 && !ExternalFileBudget::fits($file_count, $time_budget)) {
            return ImportReport::refused($file_name, $showcase_name, [['code' => 'time_budget', 'args' => []]], $warnings);
        }

        $batch_hash = (new StringUtil())->generatePublicId();

        $status = $manager->newEntryStatus();

        $temp = new ExternalFileTempArea();

        // Whatever the request does after this point, the temporary files are removed (section 5.8.9).
        register_shutdown_function([$temp, 'cleanup']);

        $budget = new ExternalFileBudget($time_budget, microtime(true));

        $validated = [];

        $failures = [];

        $option_lookup = $this->optionLookup();

        try {
            foreach ($entries as $index => $raw) {
                $position = $index + 1;

                // The option values are translated first, from value_id to field_data_id (decision D128): an unknown token
                // refuses the entry before any file of it is taken.
                $option_errors = [];

                $posted = $this->postedValues($raw, $option_lookup, $position, $option_errors);

                if ($option_errors !== []) {
                    $failures[] = [
                        'position' => $position,
                        'subject' => (string)($raw['subject'] ?? ''),
                        'errors' => $option_errors,
                    ];

                    continue;
                }

                $prepared = $this->prepareFiles($raw, $temp, $budget);

                if ($prepared['errors'] !== []) {
                    $failures[] = [
                        'position' => $position,
                        'subject' => (string)($raw['subject'] ?? ''),
                        'errors' => $prepared['errors'],
                    ];

                    continue;
                }

                $entry = new EntryEntity();

                $manager->attachFields($entry);

                $entry_data = array_merge(
                    (array)$entry,
                    $manager->allowedEntryInput($posted),
                    [
                        'entry_id' => $entry->entry_id,
                        'user_id' => (int)$this->showcase->current_user->uid,
                        'post_hash' => $batch_hash,
                    ],
                    ['status' => $status]
                );

                // The files are checked and will be attached: the validator counts them as attachments of their fields.
                $manager->pending_file_counts = $prepared['counts'];

                $preview = $manager->generateEntry($entry_data);

                $manager->validateSet($preview, EntriesManager::VALIDATION_METHOD_INSERT);

                $valid = $manager->validateEntry();

                $manager->pending_file_counts = [];

                if ($valid) {
                    $validated[] = ['entry' => $preview, 'files' => $prepared['files'], 'counts' => $prepared['counts']];
                } else {
                    $failures[] = [
                        'position' => $position,
                        'subject' => (string)($raw['subject'] ?? ''),
                        'errors' => array_values($manager->validateGetError()),
                    ];
                }
            }

            $limit_problems = $this->limitProblems($count);

            if ($failures !== [] || $limit_problems !== []) {
                return new ImportReport(
                    ImportReport::FAILED,
                    $file_name,
                    $showcase_name,
                    $count,
                    0,
                    $limit_problems,
                    $failures,
                    $warnings,
                    count($validated),
                );
            }

            if ($validate_only) {
                return new ImportReport(ImportReport::VALIDATED, $file_name, $showcase_name, $count, 0, [], [], $warnings, $count);
            }

            return $this->write($validated, $file_name, $showcase_name, $batch_hash, $data, $warnings);
        } finally {
            $manager->pending_file_counts = [];

            $temp->cleanup();
        }
    }

    /**
     * Inserts the validated entries in one transaction, and attaches their files through the form's attachment pipeline
     * (section 5.9). Any failure rolls the whole import back, and removes every file it stored.
     *
     * @param array<int, array{entry: EntryEntity, files: array<int, array<string, mixed>>, counts: array<int, int>}> $validated
     */
    private function write(array $validated, string $file_name, string $showcase_name, string $batch_hash, array $data, array $warnings): ImportReport
    {
        $manager = $this->showcase->entries_manager;

        $uploads = rtrim((string)$this->showcase->showcase->attachments_uploads_path, '/');

        // The transaction keeps the files this import stores (a file and its thumbnail): rollback() and the shutdown guard
        // remove them, also when the request ends before COMMIT (decision D59).
        $transaction = new ImportTransaction(
            $this->showcase->database,
            (int)$this->showcase->showcase->showcase_id,
            $batch_hash,
            SchemaManager::engine(),
            $uploads,
        );

        $external = 0;

        try {
            $transaction->begin();

            // The import's transaction covers the rows and the cache of the multiple-choice fields too (decision D188).
            $this->showcase->entries_repository->setCallerTransaction(true);

            foreach ($validated as $item) {
                $manager->pending_file_counts = $item['counts'];

                try {
                    $manager->validateSet($item['entry'], EntriesManager::VALIDATION_METHOD_INSERT);

                    $saved = $manager->validationEntryInsert();
                } finally {
                    $manager->pending_file_counts = [];
                }

                $transaction->record((int)$saved->entry_id);

                foreach ($item['files'] as $file) {
                    // A new manager per file: the attachments manager keeps the data of the upload it made last.
                    $result = (new AttachmentsManager($this->showcase))->uploadAttachment(
                        [
                            'name' => $file['name'],
                            'type' => $file['mime'],
                            'tmp_name' => $file['path'],
                            'size' => $file['size'],
                            'error' => 0,
                            'local_file' => true,
                        ],
                        $saved,
                        (int)$file['field_id'],
                        $file['definition'],
                    );

                    if (isset($result['error'])) {
                        throw new RuntimeException('attachment');
                    }

                    $transaction->recordFile($uploads . '/' . (string)$result['file_name']);

                    if (!empty($result['thumbnail_name'])) {
                        $transaction->recordFile($uploads . '/' . (string)$result['thumbnail_name']);
                    }

                    $transaction->recordAttachment((int)$result['attachment_id']);

                    $external++;
                }

                // The files of each multiple-file field get their display order and the field's cache (decision D61).
                $manager->finishFiles($saved);
            }

            $this->logImport($file_name, count($validated), $data, $external);

            $transaction->commit();
            $this->showcase->entries_repository->setCallerTransaction(false);
        } catch (Throwable $exception) {
            $this->showcase->entries_repository->setCallerTransaction(false);
            $transaction->rollback();

            self::logWriteFailure($exception);

            return new ImportReport(
                ImportReport::FAILED,
                $file_name,
                $showcase_name,
                count($validated),
                0,
                [['code' => 'write', 'args' => []]],
                [],
                $warnings,
                count($validated),
            );
        }

        return new ImportReport(
            ImportReport::COMPLETED,
            $file_name,
            $showcase_name,
            count($validated),
            count($validated),
            [],
            [],
            $warnings,
            count($validated),
        );
    }

    /**
     * The number of file values the file holds (a non-empty value of a file field, in any entry).
     *
     * @param array<int, mixed> $entries
     * @param string[] $file_keys
     */
    private function fileValueCount(array $entries, array $file_keys): int
    {
        $count = 0;

        foreach ($entries as $entry) {
            $fields = is_array($entry['fields'] ?? null) ? $entry['fields'] : [];

            foreach ($file_keys as $key) {
                // A list of file URLs counts once per URL (decision D197: the import's file limits count every file).
                if (isset($fields[$key]) && is_array($fields[$key])) {
                    $count += count(array_filter($fields[$key], static fn(mixed $url): bool => $url !== '' && $url !== null));

                    continue;
                }

                if (isset($fields[$key]) && $fields[$key] !== '') {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * Takes the files of one entry: each file field value is a URL, read and checked (section 5.9, phase 1). Nothing is
     * written. A failure of any file is an error of the entry.
     *
     * @return array{files: array<int, array<string, mixed>>, errors: string[], counts: array<int, int>}
     */
    private function prepareFiles(array $raw, ExternalFileTempArea $temp, ExternalFileBudget $budget): array
    {
        $result = ['files' => [], 'errors' => [], 'counts' => []];

        $values = is_array($raw['fields'] ?? null) ? $raw['fields'] : [];

        $language = $this->showcase->language;

        foreach ($this->showcase->custom_fields_collection as $field) {
            if ($field->html_type !== FieldHtmlTypes::File || !$field->canFill()) {
                continue;
            }

            $value = $values[$field->field_key] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            $field_id = (int)$field->field_id;

            // A multiple-file field takes an ordered list of file URLs (decision D182); each one is a file of its own.
            $several = MultipleChoiceUtil::isMultiple(FieldHtmlTypes::File, $field->allow_multiple_values);
            $tokens = $several && is_array($value) ? array_values($value) : [$value];

            if (count($tokens) > MultipleChoiceUtil::MAX_FILES) {
                $language->load('datahandler_myshowcase', false, true);

                $result['errors'][] = $language->sprintf(
                    $language->myshowcase_datahandler_file_count_maximum,
                    $this->showcase->entries_manager->fieldLabel($field),
                    (string)MultipleChoiceUtil::MAX_FILES
                );

                continue;
            }

            foreach ($tokens as $token) {
                if ($token === null || $token === '') {
                    continue;
                }

                $text = $this->scalarText($token);

                try {
                    $file = $this->takeFile($text, $field, $temp, $budget);
                } catch (ExternalFileException $exception) {
                    // The message names the field and the file (the URL it was given), and the reason (batch S2, A.2)
                    $result['errors'][] = $language->sprintf(
                        $language->myshowcase_import_file_error,
                        $this->showcase->entries_manager->fieldLabel($field),
                        $this->reasonText($exception->reason),
                        $text
                    );

                    continue;
                }

                $result['files'][] = $file + [
                    'field_id' => $field_id,
                    'definition' => $this->showcase->collection_fields[$field_id],
                ];

                $result['counts'][$field_id] = ($result['counts'][$field_id] ?? 0) + 1;
            }
        }

        return $result;
    }

    /**
     * One file of an import: the URL's syntax, then either this board's own file (decision D52) or the fetcher, then the
     * checks an upload makes. The result is the checked file in the temporary area.
     *
     * @return array{path: string, name: string, mime: string, size: int}
     * @throws ExternalFileException
     */
    private function takeFile(string $text, CustomFieldEntity $field, ExternalFileTempArea $temp, ExternalFileBudget $budget): array
    {
        $access = new AttachmentAccess($this->showcase);

        $url = ExternalUrl::parse($text, $access->ownPorts($text));

        $types = $access->attachmentTypes();

        // The extensions the field takes (decision D199) narrow the types of the showcase: a file of another type is refused as
        // a type before anything is written.
        $field_extensions = array_values(array_filter(array_map('trim', explode(',', strtolower((string)$field->file_types)))));

        if ($field_extensions !== []) {
            $types = array_values(array_filter(
                $types,
                static fn(array $type): bool => in_array(strtolower((string)$type['file_extension']), $field_extensions, true)
            ));
        }

        $field_bytes = $field->maximum_size > 0 ? $field->maximum_size * 1024 : 0;

        $own = $access->ownAttachment($url);

        if ($own !== null) {
            if ($access->decide($own, false, $types) !== AttachmentAccess::ALLOWED) {
                throw new ExternalFileException('not_downloadable');
            }

            $source = rtrim((string)$this->showcase->showcase->attachments_uploads_path, '/') . '/' . (string)$own['file_name'];

            $path = $temp->newFile('.part');

            if (!is_file($source) || !copy($source, $path)) {
                throw new ExternalFileException('unknown');
            }

            $download = new ExternalFileDownload($path, (int)filesize($path), $text);
        } else {
            if (!ImportSettings::externalFilesEnabled()) {
                throw new ExternalFileException('disabled');
            }

            if (!function_exists('curl_init')) {
                throw new ExternalFileException('curl_missing');
            }

            $budget->reserveFile();

            $max = $field_bytes > 0 ? min($field_bytes, ExternalFileLimits::CEILING_BYTES) : ExternalFileLimits::CEILING_BYTES;

            $fetcher = new ExternalFileFetcher(new DnsExternalFileResolver(), new CurlExternalFileTransport(), $temp);

            $download = $fetcher->download($text, $max, $budget->secondsLeft(microtime(true)));

            try {
                $budget->addBytes($download->bytes);
            } catch (ExternalFileException $exception) {
                @unlink($download->path);

                throw $exception;
            }
        }

        $checked = (new ExternalFileAcceptance($types))->accept($download, $url, $field_bytes);

        return ['path' => $download->path, 'name' => $checked['name'], 'mime' => $checked['mime'], 'size' => $checked['size']];
    }

    private function reasonText(string $reason): string
    {
        $language = $this->showcase->language;

        return (string)($language->{'myshowcase_import_file_reason_' . $reason} ?? $language->myshowcase_import_file_reason_unknown);
    }

    /**
     * The option values of each option field of the showcase: value_id => field_data_id, by field key. A value_id that
     * two options of one field share is taken from the option that comes first (display order, then field_data_id).
     * A blank value_id is not a token and is left out.
     *
     * @return array<string, array<string, int>>
     */
    private function optionLookup(): array
    {
        $lookup = [];

        foreach ($this->showcase->custom_fields_collection as $field) {
            if (!in_array($field->html_type, EntriesExporter::OPTION_HTML_TYPES, true)) {
                continue;
            }

            $lookup[$field->field_key] = [];

            $options = fieldDataGet(
                ["field_id='" . (int)$field->field_id . "'"],
                ['field_data_id', 'value_id'],
                ['order_by' => 'display_order, field_data_id']
            );

            foreach ($options as $option_id => $option) {
                $token = (string)$option['value_id'];

                if ($token === '' || $token === '0' || isset($lookup[$field->field_key][$token])) {
                    continue;
                }

                $lookup[$field->field_key][$token] = (int)$option_id;
            }
        }

        return $lookup;
    }

    /**
     * The value of an option field as the validator takes it: the field_data_id of the option whose value_id the file
     * gives (decision D128). A blank is written as the form writes it: 0 for an optional field (T26), '' for a required one,
     * which the validator then refuses. A token that is no value_id of an option of this field is an error of the entry.
     *
     * @param array<string, int> $lookup value_id => field_data_id, for this field
     * @param string[] $errors
     */
    private function optionPosted(CustomFieldEntity $field, mixed $value, array $lookup, int $position, array &$errors): string
    {
        $token = $this->scalarText($value);

        // A multiple-choice field has no blank option: a blank is no value (decision D122), not the option 0 of T26.
        if ($token === '' && MultipleChoiceUtil::isMultiple((string)$field->html_type, $field->allow_multiple_values)) {
            return '';
        }

        $posted = self::optionPostedValue($token, (bool)$field->is_required, $lookup);

        if ($posted === null) {
            $language = $this->showcase->language;

            $errors[] = $language->sprintf(
                $language->myshowcase_import_export_error_option_token,
                $position,
                $token,
                $this->showcase->entries_manager->fieldLabel($field)
            );

            return '';
        }

        return $posted;
    }

    /**
     * The value of a multiple-choice field: the list of the field_data_ids of the value_ids the file gives, in the order of
     * the file (the validator puts them in option order). A string is one value (a file with one value stays valid). A
     * value_id that is no option of the field is an error of the entry, with its reason (decision D182).
     *
     * @param array<string, int> $lookup value_id => field_data_id, for this field
     * @param string[] $errors
     * @return string[]
     */
    private function optionListPosted(CustomFieldEntity $field, mixed $value, array $lookup, int $position, array &$errors): array
    {
        $tokens = is_array($value) ? array_values($value) : [$value];

        $posted = [];

        foreach ($tokens as $token_value) {
            $token = $this->scalarText($token_value);

            if ($token === '' || $token === '0') {
                continue;
            }

            if (!isset($lookup[$token])) {
                $language = $this->showcase->language;

                $errors[] = $language->sprintf(
                    $language->myshowcase_import_export_error_option_token,
                    $position,
                    $token,
                    $this->showcase->entries_manager->fieldLabel($field)
                );

                return [];
            }

            $posted[] = (string)$lookup[$token];
        }

        return $posted;
    }

    /**
     * The posted value of one option token: the field_data_id of the option with that value_id, or the blank the form posts
     * (0 for an optional field, '' for a required one). Null when the token is no value_id of the field's options.
     *
     * @param array<string, int> $lookup value_id => field_data_id, for this field
     */
    public static function optionPostedValue(string $token, bool $required, array $lookup): ?string
    {
        if ($token === '' || $token === '0') {
            return $required ? '' : '0';
        }

        return isset($lookup[$token]) ? (string)$lookup[$token] : null;
    }

    /**
     * The values of one entry as the form would post them: the subject and message as given, and every fillable field:
     * the value of the file, or the field's default when the file leaves it out (T20). A file value of null is an absent one.
     * An option value is translated from its value_id (optionPosted()); an unknown token is added to $errors.
     *
     * @param array<string, array<string, int>> $option_lookup
     * @param string[] $errors
     * @return array<string, mixed>
     */
    private function postedValues(array $raw, array $option_lookup, int $position, array &$errors): array
    {
        $posted = [];

        if (isset($raw['subject'])) {
            $posted['subject'] = $this->scalarText($raw['subject']);
        }

        if (isset($raw['message'])) {
            $posted['message'] = $this->scalarText($raw['message']);
        }

        $values = is_array($raw['fields'] ?? null) ? $raw['fields'] : [];

        foreach ($this->showcase->custom_fields_collection as $field) {
            if (!$field->canFill()) {
                continue;
            }

            // A file field is never posted as a value: its file is attached after the entry is saved, as the form does
            // (the validator counts the attachments of the field instead).
            if ($field->html_type === FieldHtmlTypes::File) {
                $posted[$field->field_key] = '';

                continue;
            }

            $value = $values[$field->field_key] ?? null;

            if ($value !== null && in_array($field->html_type, EntriesExporter::OPTION_HTML_TYPES, true) &&
                MultipleChoiceUtil::isMultiple((string)$field->html_type, $field->allow_multiple_values)) {
                $posted[$field->field_key] = $this->optionListPosted(
                    $field,
                    $value,
                    $option_lookup[$field->field_key] ?? [],
                    $position,
                    $errors
                );

                continue;
            }

            if ($value !== null && in_array($field->html_type, EntriesExporter::OPTION_HTML_TYPES, true)) {
                $posted[$field->field_key] = $this->optionPosted(
                    $field,
                    $value,
                    $option_lookup[$field->field_key] ?? [],
                    $position,
                    $errors
                );

                continue;
            }

            $posted[$field->field_key] = $value === null ? $this->defaultValue($field) : $this->scalarText($value);
        }

        return $posted;
    }

    /**
     * The value a field gets when the file does not give one: the same pre-fill as the form (T20). A field with no
     * default is '' and the validator decides (a required one is then refused).
     */
    private function defaultValue(CustomFieldEntity $field): string
    {
        return match ((int)$field->default_type) {
            FieldDefaultTypes::AsDefined => (string)$field->default_value,
            FieldDefaultTypes::CurrentTimestamp => date('Y-m-d H:i:s', TIME_NOW),
            FieldDefaultTypes::UUID => (new UuidUtil())->generateUuidV4(),
            default => '',
        };
    }

    private function scalarText(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return is_scalar($value) ? (string)$value : '';
    }

    /**
     * The per-user entry limit, checked for the whole file (T21): entries already there plus those in the file must fit.
     *
     * @return list<array{code: string, args: list<mixed>}>
     */
    private function limitProblems(int $count): array
    {
        $manager = $this->showcase->entries_manager;

        $limit = $manager->entryPostLimit();

        if ($limit === 0 || $manager->canPostEntries($count)) {
            return [];
        }

        return [['code' => 'entry_limit', 'args' => [$limit, $manager->userEntriesCount(), $count]]];
    }

    /**
     * Writes the cause of a failed write to the board's error log, as the other errors of the board are written. The user
     * sees only the generic report (decision T6).
     */
    public static function logWriteFailure(Throwable $exception): void
    {
        global $error_handler;

        $line = self::describeFailure($exception);

        if (is_object($error_handler) && method_exists($error_handler, 'log_error')) {
            $error_handler->log_error(E_WARNING, 'MyShowcase import: the entries could not be written. ' . $line, $exception->getFile(), $exception->getLine());

            return;
        }

        error_log('MyShowcase import: the entries could not be written. ' . $line);
    }

    /**
     * The class, the message and the place of an exception, for the log. The message has its quoted literals removed: a
     * database error carries the query, and the query carries the values of the file. No path of the server beyond the
     * file's base name is written.
     */
    public static function describeFailure(Throwable $exception): string
    {
        $message = preg_replace(["/'(?:[^'\\\\]|\\\\.)*'/", '/"(?:[^"\\\\]|\\\\.)*"/'], '?', $exception->getMessage()) ?? '';

        return sprintf(
            '%s: %s (%s:%d)',
            $exception::class,
            substr($message, 0, 200),
            basename($exception->getFile()),
            $exception->getLine()
        );
    }

    /**
     * One row of myshowcase_logs for the import: who, when, which file (its name and its SHA-256) and how many entries.
     */
    private function logImport(string $file_name, int $entries, array $data, int $external_files = 0): void
    {
        $this->showcase->database->insert_query('myshowcase_logs', [
            'showcase_id' => (int)$this->showcase->showcase->showcase_id,
            'type_id' => self::LOG_TYPE_IMPORT,
            'unique_id' => 0,
            'user_id' => (int)$this->showcase->current_user->uid,
            'log_time' => gmdate('Y-m-d H:i:s', TIME_NOW),
            'log_data' => json_encode([
                'file' => substr(basename($file_name), 0, 120),
                'entries' => $entries,
                'external_files' => $external_files,
                'exported_at' => (string)($data['header']['generated'] ?? ''),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '',
        ]);
    }

    private function collectionName(): string
    {
        $collection = collectionGet(
            ["collection_id='" . (int)$this->showcase->showcase->collection_id . "'"],
            ['name']
        )[$this->showcase->showcase->collection_id] ?? [];

        return (string)($collection['name'] ?? '');
    }

    private function parseCode(XmlFileException $exception): string
    {
        return match ($exception->reason) {
            XmlFileException::REASON_DOCTYPE => 'doctype',
            XmlFileException::REASON_TOO_LARGE => 'too_large',
            XmlFileException::REASON_NOT_EXPORT => 'not_export',
            default => 'parse',
        };
    }
}
