<?php
/**
 * MyShowcase Plugin for MyBB - Main Plugin
 * Copyright 2012 CommunityPlugins.com, All Rights Reserved
 *
 * Website: https://github.com/Sama34/MyShowcase-System
 * Version 2.5.2
 * License: Creative Commons Attribution-NonCommerical ShareAlike 3.0
 * http://creativecommons.org/licenses/by-nc-sa/3.0/legalcode
 * File: \inc\plugins\myshowcase.php
 *
 */

declare(strict_types=1);

namespace MyShowcase\Controller;

use JetBrains\PhpStorm\NoReturn;
use MyBB;
use MyShowcase\Entity\CustomFieldEntity;
use MyShowcase\Entity\EntryEntity;
use MyShowcase\Enum\CacheDataTypes;
use MyShowcase\Enum\ContentStatuses;
use MyShowcase\Enum\FieldHtmlTypes;
use MyShowcase\Enum\Routes;
use MyShowcase\Enum\UserPermissions;
use MyShowcase\Repository\AttachmentsRepository;
use MyShowcase\Service\AttachmentAccess;
use MyShowcase\Showcase;
use MyShowcase\System\ExceptionInvalidRangeHeader;
use MyShowcase\System\ExceptionNonExistentFile;
use MyShowcase\System\ExceptionUnreadableFile;
use MyShowcase\System\ExceptionUnsatisfiableRange;
use MyShowcase\System\PartialFileServlet;
use MyShowcase\System\RangeHeader;
use Random\RandomException;

use function MyShowcase\Plugin\Functions\attachmentLogInsert;
use function MyShowcase\Plugin\Functions\hooksRun;

use const MyShowcase\Plugin\Core\TABLES_DATA;
use const MyShowcase\ROOT;

class AttachmentsController extends BaseController
{
    private readonly AttachmentsRepository $attachments_repository;
    public array $attachment_data;
    public bool $is_thumbnail = true;
    public int $download_count_increase = 1;

    /**
     * @throws RandomException
     */
    #[NoReturn]
    public function uploadAttachment(
        ?string $post_hash = null,
        ?string $entry_public_id = null,
    ): void {
        $this->verifyPassword();

        global $mybb, $lang;

        if (!verify_post_check($mybb->get_input('my_post_key'), true)) {
            $this->errorNoPermission(403);
        }

        if (!$this->showcase->showcase->attachments_allow_in_entries ||
            !$this->showcase->current_user->hasPermission(UserPermissions::AttachmentsCanUpload)) {
            $this->errorNoPermission();
        }

        $field_id_input = $mybb->get_input('field_id', \MyBB::INPUT_INT);

        /** @var CustomFieldEntity|false $field */
        $field = $this->showcase->custom_fields_collection->offsetGet($field_id_input);

        if (!$field instanceof CustomFieldEntity || empty($field->field_id)) {
            $this->errorNoPermission();
        }

        $field_key = $field->field_key;

        if (empty($_FILES[$field_key])) {
            $this->error($lang->myshowcase_create_update_attachment_error_missing_file, 400);
        }

        $field_definition = $this->showcase->collection_fields[$field->field_id];

        if ($field_definition['html_type'] !== FieldHtmlTypes::File ||
            !is_member($field_definition['allowed_groups_fill'])) {
            $this->errorNoPermission();
        }

        $entry_id = null;

        if ($post_hash === null) {
            $where_clauses = ["public_id='{$this->showcase->database->escape_string((string)$entry_public_id)}'"];

            if ($visibility_clause = $this->showcase->entries_manager->visibilityWhereClause('entry_data')) {
                $where_clauses[] = $visibility_clause;
            }

            $entry = $this->showcase->entries_repository->queryEntry(
                $where_clauses,
                ['entry_id', 'public_id', 'post_hash', 'status', 'user_id'],
            );

            if (!$entry) {
                $this->errorNoPermission();
            }

            $this->showcase->entries_manager->addEntry($entry);

            $entry = $this->showcase->entries_manager->getEntryByID($entry['entry_id']);

            // Files of an existing entry: whoever may edit the entry.
            if (!$this->showcase->current_user->hasPermission(UserPermissions::EntriesCanUpdate) ||
                (!$this->isEntryOwner($entry) && !$this->isEntryModerator())) {
                $this->errorNoPermission();
            }

            $entry_id = $entry->entry_id;
        } else {
            // Files of an entry being created: whoever may create entries.
            if (!$this->showcase->current_user->hasPermission(UserPermissions::EntriesCanPost)) {
                $this->errorNoPermission();
            }

            $entry = new EntryEntity(post_hash: $post_hash, user_id: $this->showcase->current_user->uid);
        }

        if ($mybb->request_method === 'post') {
            require_once MYBB_ROOT . 'inc/functions_upload.php';

            $upload_attachment_result = $this->showcase->attachments_manager->uploadAttachment(
                $_FILES[$field_key],
                $entry,
                field_id: $field->field_id,
                field_definition: $field->field_id ? $this->showcase->collection_fields[$field->field_id] : [],
                do_watermark: $mybb->get_input('attachment_watermark_file', MyBB::INPUT_BOOL),
            );

            if (isset($upload_attachment_result['error'])) {
                $this->error($upload_attachment_result['error'], 400);
            } else {
                $this->success([
                    'id' => $upload_attachment_result['attachment_id'],
                    'path' => $upload_attachment_result['file_name'],
                    'url' => $this->showcase->routing->url(
                            Routes::AttachmentDownload,
                            [
                                'attachment_public_id' => $upload_attachment_result['public_id'],
                                'attachment_name' => $upload_attachment_result['attachment_name'],
                            ],
                        ),
                    'filename' => basename($_FILES[$field_key]['name']),
                    'size' => $upload_attachment_result['file_size'],
                    'type' => $upload_attachment_result['mime_type'],
                    'status' => 'success', // error, awaiting
                    'message' => $this->showcase->language->myshowcase_attachment_upload_success,
                    'key' => $upload_attachment_result['attachment_id'],
                    'metadata' => [
                        'width' => empty($upload_attachment_result['dimensions']) ? '' : explode(
                            'x',
                            $upload_attachment_result['dimensions']
                        )[0],
                        'height' => empty($upload_attachment_result['dimensions']) ? '' : explode(
                            'x',
                            $upload_attachment_result['dimensions']
                        )[1],
                        'author' => $mybb->user['username'] ?? '',
                    ],
                ]);
            }
        }
    }

    #[NoReturn]
    public function getAttachments(
        ?string $post_hash = null,
        ?string $entry_public_id = null,
        ?string $entry_slug_custom = null,
    ): void {
        $this->verifyPassword();

        global $db;

        $where_clauses = ["showcase_id='{$this->showcase->showcase->showcase_id}'"];

        if ($post_hash === null) {
            $entry_id = (int)($this->showcase->entries_repository->queryEntry(
                ["public_id='{$db->escape_string($entry_public_id ?? '')}'"],
                ['entry_id'],
            )['entry_id'] ?? 0);

            $where_clauses[] = "entry_id='{$entry_id}'";
        } else {
            $where_clauses[] = "post_hash='{$db->escape_string($post_hash)}'";
        }

        global $mybb;

        $field_key = $mybb->get_input('field_key');

        if ($field_key) {
            $field_id = array_filter(
                $this->showcase->collection_fields,
                fn($field_data) => $field_data['field_key'] === $field_key
            )[0]['field_id'] ?? 0;

            if (empty($field_id)) {
                $this->errorNoPermission();
            }

            $field_definition = $this->showcase->collection_fields[$field_id];

            if ($field_definition['html_type'] !== FieldHtmlTypes::File ||
                !is_member($field_definition['allowed_groups_fill'])) {
                $this->errorNoPermission();
            }
        }

        $attachmentObjects = $this->showcase->attachments_repository->queryAttachments(
            $where_clauses,
            [
                'attachment_name',
                'mime_type',
                'file_size',
                'public_id',
            ]
        );

        foreach ($attachmentObjects as $attachment_id => $attachment_data) {
            $attachmentObjects[$attachment_id]['url'] = $this->showcase->routing->url(
                    Routes::AttachmentDownload,
                    [
                        'attachment_public_id' => $attachment_data['public_id'],
                        'attachment_name' => $attachment_data['attachment_name'],
                    ],
                );
        }

        $this->success(array_values($attachmentObjects));
    }

    #[NoReturn]
    public function downloadAttachment(
        string $attachment_public_id,
        string $attachment_name,
    ): void {
        $this->is_thumbnail = false;

        $this->viewThumbnail($attachment_public_id, $attachment_name);
    }

    #[NoReturn]
    public function viewThumbnail(
        string $attachment_public_id,
        string $attachment_name,
    ): void {
        $this->verifyPassword(true);

        global $mybb, $db;
        global $lang;

        $lang->load('messages');

        $this->attachment_data = $this->showcase->attachments_repository->queryAttachment(
            [
                "showcase_id='{$this->showcase->showcase->showcase_id}'",
                "public_id='{$db->escape_string($attachment_public_id)}'",
                "attachment_name='{$db->escape_string($attachment_name)}'",
            ],
            array_keys(TABLES_DATA['myshowcase_attachments']),
        );

        // An unknown id gets the same answer as an attachment the user may not see, so the two cannot be told apart.
        if (empty($this->attachment_data['attachment_id']) || empty($this->attachment_data['attachment_name'])) {
            $this->error($lang->error_invalidattachment, 404);
        }

        // Files uploaded with a form that was not saved yet have no entry. The file of an entry that no longer exists is not
        // served to anyone (AttachmentAccess::decide() answers it like an unknown file).
        if ((int)$this->attachment_data['entry_id']) {
            $entry_data = $this->showcase->entries_repository->queryEntry(
                ["entry_id='" . (int)$this->attachment_data['entry_id'] . "'"],
                ['entry_id', 'user_id', 'post_hash', 'status']
            );

            if (empty($entry_data['entry_id'])) {
                $this->error($lang->error_invalidattachment, 404);
            }

            $this->showcase->entries_manager->addEntry($entry_data);
        }

        hooksRun('controller_attachments_download_start', $this);

        // The decision of who may get the file is AttachmentAccess::decide(), the one rule set shared with the export and
        // the import (decision D58). The file and its thumbnail answer the same, except that a thumbnail needs no download
        // permission: that is decided on what was requested, before a missing thumbnail falls back to the image below.
        $user_id = (int)$this->showcase->current_user->uid;

        $is_owner = $user_id > 0 && $user_id === (int)$this->attachment_data['user_id'];

        $access = new AttachmentAccess($this->showcase);

        $attachment_types = $access->attachmentTypes();

        $decision = $access->decide($this->attachment_data, $this->is_thumbnail, $attachment_types);

        if ($decision === AttachmentAccess::HIDDEN) {
            $this->error($lang->error_invalidattachment, 404);
        }

        if ($decision === AttachmentAccess::FORBIDDEN) {
            $this->errorNoPermission(403);
        }

        $attachment_file_extension = my_strtolower(get_extension($this->attachment_data['attachment_name']));

        $attachment_mime_type = my_strtolower($this->attachment_data['mime_type']);

        $attachment_type_data = $access->attachmentType($this->attachment_data, $attachment_types) ?? [];

        $absolute_uploads_path = mk_path_abs($this->showcase->showcase->attachments_uploads_path);

        // An image without a thumbnail (WebP, smaller than the thumbnail box) shows its file instead; other files show
        // the icon of their type.
        if ($this->is_thumbnail && ((string)$this->attachment_data['thumbnail_name'] === '' ||
                !is_file($absolute_uploads_path . '/' . $this->attachment_data['thumbnail_name']))) {
            if (!str_starts_with($attachment_mime_type, 'image/')) {
                header('Location: ' . $mybb->settings['bburl'] . '/' . str_replace('{theme}', 'images', (string)$attachment_type_data['type_icon']));

                exit;
            }

            $this->is_thumbnail = false;

            $this->download_count_increase = 0;
        }

        // Only increment the download count if this is not a thumbnail
        if ($this->download_count_increase && !$this->is_thumbnail && !$is_owner) {
            $this->showcase->attachments_repository->updateAttachment(
                ['downloads' => $this->attachment_data['downloads'] + $this->download_count_increase],
                (int)$this->attachment_data['attachment_id']
            );

            $releaseId = (int)($this->attachment_data['release_id'] ?? 0);

            if ($releaseId > 0) {
                $this->showcase->releases_manager->incrementReleaseDownloads(
                    $releaseId,
                    (int)$this->showcase->showcase->showcase_id,
                    (int)$this->attachment_data['entry_id']
                );
            }
        }

        // basename isn't UTF-8 safe. This is a workaround.
        $attachment_file_name = ltrim(basename(' ' . $this->attachment_data['attachment_name']));

        hooksRun('controller_attachments_download_intermediate', $this);

        if ($this->is_thumbnail) {
            header("Content-disposition: filename=\"{$attachment_file_name}\"");

            header(
                'Content-type: ' . match ($attachment_file_extension) {
                    'gif' => 'image/gif',
                    'bmp' => 'image/bmp',
                    'png' => 'image/png',
                    'jpg', 'jpeg', 'jpe' => 'image/jpeg',
                    default => 'image/unknown',
                }
            );

            header(
                'Content-length: ' . filesize($absolute_uploads_path . '/' . $this->attachment_data['thumbnail_name'])
            );

            $handle = fopen($absolute_uploads_path . '/' . $this->attachment_data['thumbnail_name'], 'rb');

            while (!feof($handle)) {
                echo fread($handle, 8192);
            }

            fclose($handle);

            exit;
        } else {
            if (!file_exists($absolute_uploads_path . '/' . $this->attachment_data['file_name'])) {
                $this->error($lang->error_invalidattachment, 404);
            }

            $file_type = $attachment_mime_type;

            switch ($attachment_mime_type) {
                case 'application/pdf':
                case 'image/bmp':
                case 'image/gif':
                case 'image/jpeg':
                case 'image/pjpeg':
                case 'image/png':
                case 'image/webp':
                case 'text/plain':
                    if (!empty($attachment_type_data['force_download'])) {
                        $disposition = 'attachment';
                    } else {
                        $disposition = 'inline';
                    }

                    break;

                default:
                    if (!$file_type) {
                        $file_type = 'application/force-download';
                    }

                    $disposition = 'attachment';
            }

            require_once ROOT . '/System/ExceptionInvalidRangeHeader.php';
            require_once ROOT . '/System/ExceptionNonExistentFile.php';
            require_once ROOT . '/System/ExceptionUnreadableFile.php';
            require_once ROOT . '/System/ExceptionUnsatisfiableRange.php';
            require_once ROOT . '/System/PartialFileServlet.php';
            require_once ROOT . '/System/RangeHeader.php';

            try {
                (new PartialFileServlet(
                    RangeHeader::createFromHeaderString(
                        RangeHeader::getRequestHeader('Range')
                    )
                ))->sendFile(
                    $absolute_uploads_path . '/' . $this->attachment_data['file_name'],
                    $file_type,
                    (int)$this->attachment_data['file_size'],
                    $attachment_file_name,
                    $disposition
                );
            } catch (ExceptionInvalidRangeHeader $e) {
                header('HTTP/1.1 400 Bad Request');
            } catch (ExceptionUnsatisfiableRange $e) {
                header('HTTP/1.1 416 Range Not Satisfiable');
            } catch (ExceptionNonExistentFile $e) {
                header('HTTP/1.1 404 Not Found');
            } catch (ExceptionUnreadableFile $e) {
                header('HTTP/1.1 500 Internal Server Error');
            } finally {
                // A file shown in place of its missing thumbnail is not a download.
                if ($this->download_count_increase) {
                    attachmentLogInsert([
                        'user_id' => $this->showcase->current_user->uid,
                        'attachment_id' => $this->attachment_data['attachment_id'],
                        'ipaddress' => $mybb->session->packedip,
                        // A DATETIME column: MySQL in strict mode refuses a Unix timestamp.
                        'dateline' => new \DateTime('@' . TIME_NOW),
                    ]);
                }
            }

            exit;
        }
    }
}