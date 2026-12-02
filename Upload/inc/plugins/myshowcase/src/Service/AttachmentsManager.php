<?php

declare(strict_types=1);

namespace MyShowcase\Service;

use MyShowcase\Util\MultipleChoiceUtil;

use DB_MySQLi;
use DB_PgSQL;
use DB_SQLite;
use MyLanguage;
use MyShowcase\Collection\Collection;
use MyShowcase\Entity\AttachmentEntity;
use MyShowcase\Entity\EntryEntity;
use MyShowcase\Entity\UserEntity;
use MyShowcase\Enum\CacheDataTypes;
use MyShowcase\Enum\ContentStatuses;
use MyShowcase\Event\EventDispatcher;
use MyShowcase\Enum\UserPermissions;
use MyShowcase\Repository\AttachmentsRepository;
use MyShowcase\Showcase;
use MyShowcase\Util\StringUtil;
use MyShowcase\Util\UuidUtil;
use MysqlPdoDbDriver;
use PostgresPdoDbDriver;
use Random\RandomException;

use function MyShowcase\Plugin\Functions\stringKeysOnly;
use function MyShowcase\Plugin\Functions\castTableFieldValue;
use function MyShowcase\Plugin\Functions\hooksRun;

use const MyShowcase\Plugin\Core\TABLES_DATA;

class AttachmentsManager
{
    public const ATTACHMENT_THUMBNAIL_SMALL = 1;
    public const WATERMARK_LOCATION_LOWER_LEFT = 1;
    public const WATERMARK_LOCATION_LOWER_RIGHT = 2;
    public const WATERMARK_LOCATION_CENTER = 3;
    public const WATERMARK_LOCATION_UPPER_LEFT = 4;
    public const WATERMARK_LOCATION_UPPER_RIGHT = 5;
    public const UPLOAD_ERROR_INI_SIZE = 1;
    public const UPLOAD_ERROR_FORM_SIZE = 2;
    public const UPLOAD_ERROR_PARTIAL = 3;
    public const UPLOAD_ERROR_NO_FILE = 4;
    public const UPLOAD_ERROR_NO_TMP_DIR = 6;
    public const UPLOAD_ERROR_CANT_WRITE = 7;
    public const UPLOAD_ERROR_INVALID = 8;
    public const UPLOAD_ERROR_FAILED = 9;
    public const ERROR_THUMBNAIL_FAILED = 3;
    public const ERROR_THUMBNAIL_TOO_SMALL = 4;
    private const FIRST_PAGE = 1;
    private readonly AttachmentsRepository $attachments_repository;
    private int $total_attachments = 0;
    private Collection $attachments;
    private array $insert_data = [];
    private array $return_data = [];
    private array $return_data_file = [];

    public function __construct(
        public readonly Showcase $showcase,
        //private readonly DB_SQLite|DB_PgSQL|PostgresPdoDbDriver|MysqlPdoDbDriver|DB_MySQLi $database,
        //private readonly MyLanguage $language,
        //private readonly User $current_user,
        //private readonly array $attachment_types,
        //private readonly EventDispatcher $event_dispatcher,
        //private readonly ConfigManager $config,
    )
    {
        $this->attachments = new Collection();
    }

    public function addAttachment(array $attachment_data): void
    {
        foreach (TABLES_DATA['myshowcase_attachments'] as $field_name => $field_definition) {
            if (isset($attachment_data[$field_name])) {
                $attachment_data[$field_name] = castTableFieldValue(
                    $attachment_data[$field_name],
                    $field_definition['type']
                );
            }
        }

        if ($this->attachments->contains($attachment_data)) {
            return;
        }

        $this->attachments[$attachment_data['attachment_id']] = new AttachmentEntity(...stringKeysOnly($attachment_data));
    }

    public function getTotalAttachments(): int
    {
        return $this->total_attachments;
    }

    /**
     * @return Collection<AttachmentEntity>
     */
    public function getAttachments(): Collection
    {
        return $this->attachments;
    }

    public function getAttachmentsEntryIDs(): array
    {
        $entry_ids = [];

        foreach ($this->attachments as $attachment_id => $attachment_data) {
            if (!empty($attachment_data->entry_id)) {
                $entry_ids[$attachment_data->entry_id] = $attachment_data->entry_id;
            }
        }

        return $entry_ids;
    }

    public function getAttachmentsByEntryID(int $entry_id): array
    {
        $attachment_objects = [];

        foreach ($this->attachments as $attachment_id => $attachment_data) {
            if ($attachment_data->entry_id === $entry_id) {
                $attachment_objects[$attachment_data->entry_id] = $attachment_data;
            }
        }

        return $attachment_objects;
    }

    public function getAttachmentByEntryID(int $entry_id): AttachmentEntity|bool
    {
        foreach ($this->attachments as $attachment_id => $attachment_data) {
            if ($attachment_data->entry_id === $entry_id) {
                return $attachment_data;
            }
        }

        return false;
    }

    /**
     * Attachment types allowed in this showcase, from the attachment types cache.
     */
    private function attachmentTypes(): array
    {
        return $this->showcase->cache_manager->get(CacheDataTypes::AttachmentTypes)[$this->showcase->showcase->showcase_id] ?? [];
    }

    public function getAttachmentByPublicId(string $attachment_public_id): AttachmentEntity|bool
    {
        foreach ($this->attachments as $attachment_id => $attachment_data) {
            if ($attachment_data->public_id === $attachment_public_id) {
                return $attachment_data;
            }
        }

        return false;
    }

    /**
     * The error to give when a file of $file_size bytes would take the user past their upload quota, null when it fits.
     * The quota is the group permission "Limit Upload Quota Amount" (AttachmentsLimitUploadQuotaAmount) in kilobytes,
     * 0 meaning unlimited; the numeric value is read with getPermission(), not hasPermission() (which only says whether
     * the permission is set).
     */
    public function uploadQuotaError(int $user_id, int $file_size): ?string
    {
        $quota_kilobytes = $this->showcase->current_user->getPermission(
            UserPermissions::AttachmentsLimitUploadQuotaAmount
        );

        if ($quota_kilobytes <= 0) {
            return null;
        }

        $quota = $quota_kilobytes * 1024;

        $user_total_usage = $this->showcase->attachments_repository->queryAttachmentSum(
            ["user_id='{$user_id}'"]
        ) + $file_size;

        if ($user_total_usage <= $quota) {
            return null;
        }

        return $this->showcase->language->sprintf(
            $this->showcase->language->error_reachedattachquota,
            get_friendly_size($quota)
        );
    }

    /**
     * @throws RandomException
     */
    /**
     * The label of a field as the forms show it: the language entry of the collection field, else the stored label, else the
     * key (the same rule as FieldTrait::label()).
     */
    private function fieldLabelOf(array $field_definition): string
    {
        $field_key = (string)($field_definition['field_key'] ?? '');
        $language = $this->showcase->language;
        $language_key = 'myshowcase_collection_field_' . $field_key;

        if (isset($language->$language_key) && $language->$language_key !== '' && $language->$language_key !== $language_key) {
            return (string)$language->$language_key;
        }

        $label = (string)($field_definition['field_label'] ?? '');

        return $label !== '' ? $label : $field_key;
    }

    public function uploadAttachment(
        array $attachment_data,
        EntryEntity $entry,
        ?int $field_id = null,
        ?array $field_definition = null,
        bool $is_update = false, // todo ?
        bool $do_watermark = false, // todo ?
    ): array
    {
        if (isset($attachment_data['error']) && $attachment_data['error'] !== 0) {
            $error_message = $this->showcase->language->myshowcase_attachments_upload_error_upload_failed . $this->showcase->language->error_uploadfailed_detail;

            $error_message .= match ($attachment_data['error']) {
                self::UPLOAD_ERROR_INI_SIZE => $this->showcase->language->error_uploadfailed_php1,
                self::UPLOAD_ERROR_FORM_SIZE => $this->showcase->language->error_uploadfailed_php2,
                self::UPLOAD_ERROR_PARTIAL => $this->showcase->language->error_uploadfailed_php3,
                self::UPLOAD_ERROR_NO_FILE => $this->showcase->language->error_uploadfailed_php4,
                self::UPLOAD_ERROR_NO_TMP_DIR => $this->showcase->language->error_uploadfailed_php6,
                self::UPLOAD_ERROR_CANT_WRITE => $this->showcase->language->error_uploadfailed_php7,
                default => $this->showcase->language->sprintf(
                    $this->showcase->language->error_uploadfailed_phpx,
                    $attachment_data['error']
                ),
            };

            return ['error' => $error_message];
        }

        // A multiple-file field takes at most MultipleChoiceUtil::MAX_FILES files (decision D197); the file that would be the next
        // one is refused before it is stored.
        if ($field_id && $field_definition && MultipleChoiceUtil::isMultiple(
            (string)($field_definition['html_type'] ?? ''),
            $field_definition['allow_multiple_values'] ?? 0
        )) {
            $owners = [];

            if (!empty($entry->entry_id)) {
                $owners[] = "entry_id='" . (int)$entry->entry_id . "'";
            }

            if (!empty($entry->post_hash)) {
                $owners[] = "post_hash='" . $this->showcase->database->escape_string((string)$entry->post_hash) . "'";
            }

            $files = $owners ? $this->showcase->attachments_repository->queryAttachmentCount([
                "field_id='" . (int)$field_id . "'",
                '(' . implode(' OR ', $owners) . ')',
            ]) : 0;

            if ($files >= MultipleChoiceUtil::MAX_FILES) {
                $this->showcase->language->load('datahandler_myshowcase', false, true);

                return ['error' => $this->showcase->language->sprintf(
                    $this->showcase->language->myshowcase_datahandler_file_count_maximum,
                    (string)($field_definition['field_key'] ?? ''),
                    (string)MultipleChoiceUtil::MAX_FILES
                )];
            }
        }

        // 'local_file' is set only by the entries importer, for a file it downloaded and checked itself (decision D53).
        // No request field can set it: the upload arrays come from PHP's $_FILES, which has no such key.
        $is_local = !empty($attachment_data['local_file']);

        if (($is_local ? false : !is_uploaded_file($attachment_data['tmp_name'])) || empty($attachment_data['tmp_name'])) {
            return ['error' => $this->showcase->language->myshowcase_attachments_upload_error_upload_failed . $this->showcase->language->error_uploadfailed_php4];
        }

        $attachment_extension = my_strtolower(get_extension($attachment_data['name']));

        // A file field may take only some extensions of the showcase's types (decision D199): the others are refused here.
        $field_extensions = array_values(array_filter(array_map(
            'trim',
            explode(',', my_strtolower((string)($field_definition['file_types'] ?? '')))
        )));

        if ($field_extensions !== [] && !in_array($attachment_extension, $field_extensions, true)) {
            $this->showcase->language->load('datahandler_myshowcase', false, true);

            return ['error' => $this->showcase->language->sprintf(
                $this->showcase->language->myshowcase_datahandler_file_type,
                (string)($attachment_data['name'] ?? ''),
                implode(', ', $field_extensions)
            )];
        }

        $attachment_mime = my_strtolower($attachment_data['type']);

        $attachment_type_data = false;

        foreach ($this->attachmentTypes() as $type_id => $type_data) {
            if ($type_data['file_extension'] === $attachment_extension &&
                $type_data['mime_type'] === $attachment_mime) {
                $attachment_type_data = $type_data;

                break;
            }
        }

        if ($attachment_type_data === false) {
            return ['error' => $this->showcase->language->error_attachtype];
        }

        if (!empty($field_id)) {
            if (empty($field_definition)) {
                return ['error' => $this->showcase->language->myshowcase_attachments_upload_error_upload_failed]; // todo, update lang
            }

            if ($attachment_data['size'] < $field_definition['minimum_size'] * 1024 && !empty($field_definition['minimum_size'])) {
                return [
                    'error' => $this->showcase->language->sprintf(
                        $this->showcase->language->myshowcase_create_update_attachment_error_size_too_low,
                        htmlspecialchars_uni($attachment_data['name']),
                        get_friendly_size($field_definition['minimum_size'] * 1024)
                    )
                ];
            }

            if ($attachment_data['size'] > $field_definition['maximum_size'] * 1024 && !empty($field_definition['maximum_size'])) {
                // The message names the field and the file (batch S2, A.2): a list of files tells which one was refused
                return [
                    'error' => $this->showcase->language->sprintf(
                        $this->showcase->language->myshowcase_create_update_attachment_error_size_too_large_field,
                        htmlspecialchars_uni($attachment_data['name']),
                        htmlspecialchars_uni($this->fieldLabelOf($field_definition)),
                        get_friendly_size($field_definition['maximum_size'] * 1024)
                    )
                ];
            }
        }

        if ($attachment_data['size'] > $attachment_type_data['maximum_size'] * 1024 && !empty($attachment_type_data['maximum_size'])) {
            return [
                'error' => $this->showcase->language->sprintf(
                    $this->showcase->language->error_attachsize,
                    htmlspecialchars_uni($attachment_data['name']),
                    $attachment_type_data['maximum_size']
                )
            ];
        }

        if (($quota_error = $this->uploadQuotaError((int)$entry->user_id, (int)$attachment_data['size'])) !== null) {
            return ['error' => $quota_error];
        }

        if (!empty($entry->entry_id)) {
            $where_clause = "entry_id='{$entry->entry_id}'";
        } else {
            $where_clause = "post_hash='{$this->showcase->database->escape_string($entry->post_hash)}'";
        }

        $existing_attachment = $this->showcase->attachments_repository->queryAttachment(
            [
                "file_name='{$this->showcase->database->escape_string($attachment_data['name'])}'",
                $where_clause
            ],
        );

        $existing_attachment_id = (int)($existing_attachment['attachment_id'] ?? 0);

        if ($existing_attachment_id && !$is_update) {
            return ['error' => $this->showcase->language->error_alreadyuploaded];
        }

        // Check if the attachment directory (YYYYMM) exists, if not, create it
        $directory_month_name = gmdate('Ym');

        if (!is_dir($this->showcase->showcase->attachments_uploads_path . '/' . $directory_month_name)) {
            mkdir($this->showcase->showcase->attachments_uploads_path . '/' . $directory_month_name);

            if (!is_dir($this->showcase->showcase->attachments_uploads_path . '/' . $directory_month_name)) {
                $directory_month_name = '';
            }
        }

        // If safe_mode is is_enabled, don't attempt to use the monthly directories as it won't work
        if (ini_get('safe_mode') || my_strtolower(ini_get('safe_mode')) === 'on') {
            $directory_month_name = '';
        }

        // All seems to be good, lets move the attachment!

        if (!empty($entry->entry_id)) {
            $file_name = "attachment_{$entry->user_id}_" . (new UuidUtil())->generateUuidV7() . "_{$entry->public_id}.attach";
        } else {
            $file_name = "attachment_{$entry->user_id}_" . (new UuidUtil())->generateUuidV7() . "_{$entry->post_hash}.attach";
        }

        $file_upload_result = $this->uploadFile($attachment_data, $file_name, $directory_month_name);

        // Failed to create the attachment in the monthly directory, just throw it in the main directory
        // uploadFile() sets "error" on failure only.
        if (!empty($file_upload_result['error']) && $directory_month_name) {
            $file_upload_result = $this->uploadFile($attachment_data, $file_name);
        }

        if ($directory_month_name) {
            $file_name = $directory_month_name . '/' . $file_name;
        }

        if (!empty($file_upload_result['error'])) {
            $error_message = $this->showcase->language->myshowcase_attachments_upload_error_upload_failed . $this->showcase->language->error_uploadfailed_detail;

            switch ($file_upload_result['error']) {
                case self::UPLOAD_ERROR_INVALID:
                    $error_message .= $this->showcase->language->error_uploadfailed_nothingtomove;

                    break;
                case self::UPLOAD_ERROR_FAILED:
                    $error_message .= $this->showcase->language->error_uploadfailed_movefailed;

                    break;
            }

            return ['error' => $error_message];
        }

        // Let's just double-check that it exists
        if (!file_exists($this->showcase->showcase->attachments_uploads_path . '/' . $file_name)) {
            return ['error' => $this->showcase->language->myshowcase_attachments_upload_error_upload_failed . $this->showcase->language->error_uploadfailed_detail . $this->showcase->language->error_uploadfailed_lost];
        }

        do {
            $public_id = (new StringUtil())->generatePublicId();

            // The unique key covers the attachments of every showcase, so the check does too.
            $unique_found = !$this->showcase->database->fetch_field(
                $this->showcase->database->simple_select(
                    'myshowcase_attachments',
                    'attachment_id',
                    "public_id='{$this->showcase->database->escape_string($public_id)}'",
                    ['limit' => 1]
                ),
                'attachment_id'
            );
        } while (!$unique_found);

        $this->insert_data = [
            'showcase_id' => $this->showcase->showcase->showcase_id,
            'public_id' => $public_id,
            'user_id' => $entry->user_id,
            'file_name' => $file_name,
            'mime_type' => my_strtolower($file_upload_result['type']),
            'file_size' => $file_upload_result['size'],
            'attachment_name' => $file_upload_result['original_filename'],
            // DATETIME columns: a DateTime is written as 'Y-m-d H:i:s'; MySQL in strict mode refuses a Unix timestamp
            // and an empty value, both of which only SQLite accepted.
            'dateline' => new \DateTime('@' . TIME_NOW),
            'update_dateline' => new \DateTime('@' . TIME_NOW),
            'status' => ContentStatuses::VisibleApproved,
            'field_id' => $field_id,
            /*'cdn_file' => 0,*/
        ];

        $this->return_data['public_id'] = $this->insert_data['public_id'];

        $this->return_data['file_name'] = $this->insert_data['file_name'];

        $this->return_data['file_size'] = $this->insert_data['file_size'];

        if (!empty($entry->entry_id)) {
            $this->insert_data['entry_id'] = $entry->entry_id;
        } else {
            $this->insert_data['post_hash'] = $entry->post_hash;
        }

        if ($is_update) {
            unset($this->insert_data['dateline']);
        }

        if (!$is_update && $this->showcase->current_user->hasPermission(UserPermissions::AttachmentsModerateNew)) {
            $this->insert_data['status'] = ContentStatuses::AwaitingApproval;
        } elseif ($is_update && $this->showcase->current_user->hasPermission(
                UserPermissions::AttachmentsModerateUpdates
            )) {
            $this->insert_data['status'] = ContentStatuses::AwaitingApproval;
        }

        // If we're uploading an image, check the MIME type compared to the image type and attempt to generate a thumbnail
        if (in_array($attachment_extension, ['gif', 'png', 'jpg', 'jpeg', 'jpe', 'webp'])) {
            $full_image_dimensions = getimagesize(
                $this->showcase->showcase->attachments_uploads_path . '/' . $file_name
            );

            if (!is_array($full_image_dimensions)) {
                delete_uploaded_file($this->showcase->showcase->attachments_uploads_path . '/' . $file_name);

                return ['error' => $this->showcase->language->myshowcase_attachments_upload_error_upload_failed];
            }

            if (!empty($attachment_type_data['image_minimum_dimensions_width'])) {
                if ($full_image_dimensions[0] < $attachment_type_data['image_minimum_dimensions_width'] ||
                    $full_image_dimensions[1] < $attachment_type_data['image_minimum_dimensions_height']) {
                    delete_uploaded_file($this->showcase->showcase->attachments_uploads_path . '/' . $file_name);

                    return [
                        'error' => $this->showcase->language->sprintf(
                            $this->showcase->language->myshowcase_attachments_upload_error_minimum_dimensions,
                            htmlspecialchars_uni($this->insert_data['attachment_name']),
                            $attachment_type_data['image_minimum_dimensions_width'],
                            $attachment_type_data['image_minimum_dimensions_height']
                        )
                    ];
                }
            }

            if (!empty($attachment_type_data['image_maximum_dimensions_width'])) {
                if ($full_image_dimensions[0] > $attachment_type_data['image_maximum_dimensions_width'] ||
                    $full_image_dimensions[1] > $attachment_type_data['image_maximum_dimensions_height']) {
                    delete_uploaded_file($this->showcase->showcase->attachments_uploads_path . '/' . $file_name);

                    return [
                        'error' => $this->showcase->language->sprintf(
                            $this->showcase->language->myshowcase_attachments_upload_error_maximum_dimensions,
                            htmlspecialchars_uni($this->insert_data['attachment_name']),
                            $attachment_type_data['image_maximum_dimensions_width'],
                            $attachment_type_data['image_maximum_dimensions_height']
                        )
                    ];
                }
            }

            // Check a list of known MIME types to establish what kind of image we're uploading
            $image_mime = match ($this->insert_data['mime_type']) {
                'image/gif' => IMAGETYPE_GIF,
                'image/jpeg', 'image/x-jpg', 'image/x-jpeg', 'image/pjpeg', 'image/jpg' => IMAGETYPE_JPEG,
                'image/png', 'image/x-png' => IMAGETYPE_PNG,
                'image/bmp', 'image/x-bmp', 'image/x-windows-bmp' => IMAGETYPE_BMP,
                'image/webp' => IMAGETYPE_WEBP,
                default => 0,
            };

            // todo, https://github.com/JamesHeinrich/phpThumb

            if (function_exists('finfo_open')) {
                $file_info = finfo_open(FILEINFO_MIME);

                $attachment_mime = my_strtolower(
                    explode(
                        ';',
                        finfo_file($file_info, $this->showcase->showcase->attachments_uploads_path . '/' . $file_name)
                    )[0] ?? ''
                );

                finfo_close($file_info);
            } elseif (function_exists('mime_content_type')) {
                $attachment_mime = my_strtolower(
                    mime_content_type(
                        MYBB_ROOT . $this->showcase->showcase->attachments_uploads_path . '/' . $file_name
                    )
                );
            }

            $this->return_data['mime_type'] = $attachment_mime;

            // we check again just in case
            if ($attachment_type_data['mime_type'] !== $attachment_mime) {
                return ['error' => $this->showcase->language->error_attachtype];
            }

            if ($full_image_dimensions[2] !== $image_mime || !$image_mime) {
                delete_uploaded_file($this->showcase->showcase->attachments_uploads_path . '/' . $file_name);

                return ['error' => $this->showcase->language->myshowcase_attachments_upload_error_invalid_type];
            }

            require_once MYBB_ROOT . 'inc/functions_image.php';

            if ($this->showcase->showcase->attachments_thumbnails_width > 0 &&
                $this->showcase->showcase->attachments_thumbnails_height > 0 &&
                in_array($image_mime, [IMAGETYPE_GIF, IMAGETYPE_JPEG, IMAGETYPE_PNG])) {
                $thumbnail_image_data = generate_thumbnail(
                    $this->showcase->showcase->attachments_uploads_path . '/' . $file_name,
                    $this->showcase->showcase->attachments_uploads_path,
                    str_replace('.attach', "_thumb.{$attachment_extension}", $file_name),
                    $this->showcase->showcase->attachments_thumbnails_width,
                    $this->showcase->showcase->attachments_thumbnails_height
                );

                // todo, maybe should just ignore ?
                if ($thumbnail_image_data['code'] === self::ERROR_THUMBNAIL_FAILED) {
                    delete_uploaded_file($this->showcase->showcase->attachments_uploads_path . '/' . $file_name);

                    return ['error' => $this->showcase->language->myshowcase_attachments_upload_error_upload_failed];
                }

                // we only generate thumbnails for large images
                if ($thumbnail_image_data['code'] !== self::ERROR_THUMBNAIL_TOO_SMALL) {
                    if (empty($thumbnail_image_data['filename'])) {
                        delete_uploaded_file($this->showcase->showcase->attachments_uploads_path . '/' . $file_name);

                        return ['error' => $this->showcase->language->myshowcase_attachments_upload_error_thumbnail_failure];
                    }

                    $this->return_data['thumbnail_name'] = $this->insert_data['thumbnail_name'] = $thumbnail_image_data['filename'];

                    $thumbnail_image_dimensions = getimagesize(
                        $this->showcase->showcase->attachments_uploads_path . '/' . $thumbnail_image_data['filename']
                    );

                    if (!is_array($thumbnail_image_dimensions)) {
                        delete_uploaded_file($this->showcase->showcase->attachments_uploads_path . '/' . $file_name);

                        return ['error' => $this->showcase->language->myshowcase_attachments_upload_error_thumbnail_failure];
                    }

                    $this->return_data['thumbnail_dimensions'] = $this->insert_data['thumbnail_dimensions'] = "{$thumbnail_image_dimensions[0]}x{$thumbnail_image_dimensions[1]}";
                }

                if ($thumbnail_image_data['code'] === self::ERROR_THUMBNAIL_TOO_SMALL) {
                    $this->return_data['thumbnail_dimensions'] = $this->insert_data['thumbnail_dimensions'] = self::ATTACHMENT_THUMBNAIL_SMALL;
                }
            }

            $watermark_image_path = MYBB_ROOT . $this->showcase->showcase->attachments_watermark_file;

            //if requested and is_enabled, watermark the master image
            if ($this->showcase->current_user->hasPermission(UserPermissions::AttachmentsWaterMarkImages) &&
                $do_watermark &&
                file_exists($watermark_image_path)) {
                //get watermark image object
                switch (strtolower(get_extension($this->showcase->showcase->attachments_watermark_file))) {
                    case 'gif':
                        $watermark_image_object = imagecreatefromgif($watermark_image_path);
                        break;
                    case 'jpg':
                    case 'jpeg':
                    case 'jpe':
                        $watermark_image_object = imagecreatefromjpeg($watermark_image_path);
                        break;
                    case 'png':
                        $watermark_image_object = imagecreatefrompng($watermark_image_path);
                        break;
                }

                if (!empty($watermark_image_object)) {
                    //get watermark size
                    $watermark_image_width = imagesx($watermark_image_object);

                    $watermark_image_height = imagesy($watermark_image_object);

                    //get size of base image
                    $image_full_details = getimagesize(
                        $this->showcase->showcase->attachments_uploads_path . '/' . $file_name
                    );

                    //set watermark location
                    switch ($this->showcase->showcase->attachments_watermark_location) {
                        case self::WATERMARK_LOCATION_LOWER_LEFT:
                            $watermark_position_x = 5;

                            $watermark_position_y = $image_full_details[1] - $watermark_image_height - 5;
                            break;
                        case self::WATERMARK_LOCATION_LOWER_RIGHT:
                            $watermark_position_x = $image_full_details[0] - $watermark_image_width - 5;

                            $watermark_position_y = $image_full_details[1] - $watermark_image_height - 5;
                            break;
                        case self::WATERMARK_LOCATION_CENTER:
                            $watermark_position_x = $image_full_details[0] / 2 - $watermark_image_width / 2;

                            $watermark_position_y = $image_full_details[1] / 2 - $watermark_image_height / 2;
                            break;
                        case self::WATERMARK_LOCATION_UPPER_LEFT:
                            $watermark_position_x = 5;

                            $watermark_position_y = 5;
                            break;
                        case self::WATERMARK_LOCATION_UPPER_RIGHT:
                            $watermark_position_x = $image_full_details[0] - $watermark_image_width - 5;

                            $watermark_position_y = 5;
                            break;
                    }

                    //get base image object
                    switch ($image_mime) {
                        case IMAGETYPE_GIF:
                            $watermarked_attachment_file = imagecreatefromgif(
                                $this->showcase->showcase->attachments_uploads_path . '/' . $file_name
                            );
                            break;
                        case IMAGETYPE_JPEG:
                            $watermarked_attachment_file = imagecreatefromjpeg(
                                $this->showcase->showcase->attachments_uploads_path . '/' . $file_name
                            );
                            break;
                        case IMAGETYPE_PNG:
                            $watermarked_attachment_file = imagecreatefrompng(
                                $this->showcase->showcase->attachments_uploads_path . '/' . $file_name
                            );
                            break;
                    }

                    if (!empty($watermarked_attachment_file) && isset($watermark_position_x) && isset($watermark_position_y)) {
                        imagealphablending($watermarked_attachment_file, true);

                        imagealphablending($watermark_image_object, true);

                        imagecopy(
                            $watermarked_attachment_file,
                            $watermark_image_object,
                            $watermark_position_x,
                            $watermark_position_y,
                            0,
                            0,
                            min($watermark_image_width, $image_full_details[0]),
                            min($watermark_image_height, $image_full_details[1])
                        );

                        //remove watermark from memory
                        imagedestroy($watermark_image_object);

                        //write modified file

                        $source_attachment_file = fopen(
                            $this->showcase->showcase->attachments_uploads_path . '/' . $file_name,
                            'w'
                        );

                        if ($source_attachment_file) {
                            ob_start();

                            switch ($image_mime) {
                                case IMAGETYPE_GIF:
                                    imagegif($watermarked_attachment_file);
                                    break;
                                case IMAGETYPE_JPEG:
                                    imagejpeg($watermarked_attachment_file);
                                    break;
                                case IMAGETYPE_PNG:
                                    imagepng($watermarked_attachment_file);
                                    break;
                            }

                            $content = ob_get_clean();

                            ob_end_clean();

                            fwrite($source_attachment_file, $content);

                            fclose($source_attachment_file);

                            imagedestroy($watermarked_attachment_file);
                        }
                    }
                }
            }

            $this->return_data['dimensions'] = $this->insert_data['dimensions'] = "{$full_image_dimensions[0]}x{$full_image_dimensions[1]}";
        }

        hooksRun('attachment_upload_update', $this);

        if ($existing_attachment_id && $is_update) {
            $this->showcase->attachments_repository->updateAttachment($this->insert_data, $existing_attachment_id);

            $attachment_id = (int)$existing_attachment_id;
        } else {
            $attachment_id = (int)$this->showcase->attachments_repository->insertAttachment($this->insert_data);
        }

        $this->return_data['attachment_id'] = $attachment_id;

        $this->return_data['attachment_name'] = $this->insert_data['attachment_name'];

        $this->return_data['file_size'] = $this->insert_data['file_size'];

        $this->return_data['mime_type'] ??= $this->insert_data['mime_type'];

        return $this->return_data;
    }

    /**
     * Actually move a file to the uploads directory
     *
     * @param array $file_data The PHP $_FILE array for the file
     * @param string $uploads_path The path to save the file in
     * @param string $file_name The file_name for the file (if blank, current is used)
     */
    public function uploadFile(array $file_data, string $file_name = '', string $uploads_path = ''): array
    {
        if (empty($file_data['name']) || $file_data['name'] === 'none' || $file_data['size'] < 1) {
            return ['error' => self::UPLOAD_ERROR_INVALID];
        }

        if (!$file_name) {
            $file_name = $file_data['name'];
        }

        $this->return_data_file['original_filename'] = preg_replace('#/$#', '', $file_data['name']);

        $file_name = preg_replace('#/$#', '', $file_name);

        $destination = $this->showcase->showcase->attachments_uploads_path . '/' . $uploads_path . '/' . $file_name;

        // A local file is copied: the importer keeps its own temporary copy until the import ends, and removes it then.
        $stored = !empty($file_data['local_file'])
            ? copy($file_data['tmp_name'], $destination)
            : move_uploaded_file($file_data['tmp_name'], $destination);

        if (!$stored) {
            return ['error' => self::UPLOAD_ERROR_FAILED];
        }

        my_chmod($this->showcase->showcase->attachments_uploads_path . '/' . $uploads_path . '/' . $file_name, '0644');

        $this->return_data_file['file_name'] = $file_name;

        $this->return_data_file['path'] = $this->showcase->showcase->attachments_uploads_path . '/' . $uploads_path;

        $this->return_data_file['type'] = $file_data['type'];

        $this->return_data_file['size'] = $file_data['size'];

        hooksRun('attachment_upload_file', $this);

        return $this->return_data_file;
    }
}