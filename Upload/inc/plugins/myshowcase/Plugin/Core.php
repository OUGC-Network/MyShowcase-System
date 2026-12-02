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

namespace MyShowcase\Plugin\Core;

use MyShowcase\Enum\ModeratorPermissions;
use MyShowcase\Enum\UserPermissions;
use MyShowcase\Enum\FormTypes;

use const MyShowcase\SETTINGS;

const SHOWCASE_STATUS_DISABLED = 0;

const SHOWCASE_STATUS_ENABLED = 1;

const MODERATOR_TYPE_USER = 0;

const MODERATOR_TYPE_GROUP = 1;

const URL = 'index.php?module=myshowcase-summary';

const ALL_UNLIMITED_VALUE = -1;

const REPORT_STATUS_PENDING = 0;

const ERROR_TYPE_NOT_INSTALLED = 1;

const ERROR_TYPE_NOT_CONFIGURED = 1;

const CHECK_BOX_IS_CHECKED = 1;

const GUEST_GROUP_ID = 1;

/** MyBB's built-in Registered usergroup on a fresh board. */
const REGISTERED_GROUP_ID = 2;

const TABLES_DATA = [
    'myshowcase_subscriptions' => [
        'subscription_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'showcase_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 1
        ],
        'content_type' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1
        ],
        'user_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'entry_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'notification_type' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1
        ],
        'dateline' => [
            'type' => 'DATETIME',
        ],
    ],
    'myshowcase_attachments' => [
        'attachment_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'public_id' => [
            'type' => 'VARCHAR',
            'size' => SETTINGS['slugLength'],
            'unique_key' => true
        ],
        'showcase_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 1
        ],
        'display_order' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'entry_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'comment_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'field_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'post_hash' => [
            'type' => 'VARCHAR',
            'size' => SETTINGS['slugLength'],
            'default' => '',
        ],
        'user_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'description' => [
            'type' => 'VARCHAR',
            'size' => 250,
            'default' => ''
        ],
        'dateline' => [
            'type' => 'DATETIME',
        ],
        'status' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1
        ],
        'update_dateline' => [ // todo, should be attachment_history_id
            'type' => 'DATETIME',
        ],
        'edit_user_id' => [ // todo, should be entry_history_id
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'file_name' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => ''
        ],
        'mime_type' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => ''
        ],
        'file_size' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'attachment_name' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => ''
        ],
        'downloads' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'release_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'target_field_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'target_value_id' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
        ],
        'file_hash' => [
            'type' => 'VARCHAR',
            'size' => 64,
            'default' => '',
        ],
        'output_sha1' => [
            'type' => 'VARCHAR',
            'size' => 40,
            'default' => '',
        ],
        'output_size' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'output_file_name' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
        ],
        'thumbnail_name' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => ''
        ],
        'thumbnail_dimensions' => [
            'type' => 'VARCHAR',
            'size' => 20,
            'default' => ''
        ],
        'dimensions' => [
            'type' => 'VARCHAR',
            'size' => 20,
            'default' => ''
        ],
        'ipaddress' => [
            'type' => 'VARBINARY',
            'size' => 16,
            'default' => '',
        ],
        //'unique_keys' => ['post_hash']
    ],
    'myshowcase_attachments_history' => [
        'attachment_history_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'public_id' => [
            'type' => 'VARCHAR',
            'size' => SETTINGS['slugLength'],
            'unique_key' => true
        ],
        'attachment_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 1
        ],
        'update_dateline' => [
            'type' => 'DATETIME',
        ],
        'edit_user_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'update_note' => [
            'type' => 'VARCHAR',
            'size' => 150,
            'default' => ''
        ],
        'description' => [
            'type' => 'VARCHAR',
            'size' => 250,
            'default' => ''
        ],
        'file_name' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => ''
        ],
        'mime_type' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => ''
        ],
        'file_size' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'attachment_name' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => ''
        ],
        'status' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1
        ],
        'thumbnail_name' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => ''
        ],
        'thumbnail_dimensions' => [
            'type' => 'VARCHAR',
            'size' => 20,
            'default' => ''
        ],
        'dimensions' => [
            'type' => 'VARCHAR',
            'size' => 20,
            'default' => ''
        ],
    ],
    'myshowcase_attachments_cdn' => [
        'log_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'session_id' => [
            'type' => 'VARCHAR',
            'size' => 32,
            'default' => ''
        ],
        'attachment_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'cdn_url' => [
            'type' => 'TEXT',
            'null' => true
        ],
        'dateline' => [
            'type' => 'DATETIME',
        ],
        'unique_keys' => ['session_attachment_id' => ['session_id', 'attachment_id']],
    ],
    'myshowcase_attachments_shared' => [
        'attachment_share_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'attachment_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 1
        ],
        'entry_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ]
    ],
    'myshowcase_attachments_download_logs' => [
        'log_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'user_id' => [
            'type' => 'INT',
            'unsigned' => true
        ],
        'attachment_id' => [
            'type' => 'INT',
            'unsigned' => true
        ],
        'ipaddress' => [
            'type' => 'VARBINARY',
            'size' => 16,
            'default' => ''
        ],
        'dateline' => [
            'type' => 'DATETIME',
        ]
    ],
    'myshowcase_comments' => [
        'comment_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'public_id' => [
            'type' => 'VARCHAR',
            'size' => SETTINGS['slugLength'],
            'unique_key' => true
        ],
        'showcase_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 1
        ],
        'entry_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'post_hash' => [
            'type' => 'VARCHAR',
            'size' => SETTINGS['slugLength'],
            'default' => '',
        ],
        'user_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'username' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
        ],
        'parent_comment_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'message' => [
            'type' => 'TEXT',
            'null' => true,
            'enable_search' => true,
        ],
        'icon_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'dateline' => [
            'type' => 'DATETIME',
        ],
        'status' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        'attachments_awaiting' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'attachments_approved' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'attachments_deleted' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'update_dateline' => [
            'type' => 'DATETIME',
        ],
        'edit_user_id' => [ // todo, should be entry_history_id
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'update_note' => [
            'type' => 'VARCHAR',
            'size' => 150,
            'default' => '',
        ],
        'allow_signature' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        'disable_smilies' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        // todo, update old data from varchar to varbinary
        'ipaddress' => [
            'type' => 'VARBINARY',
            'size' => 16,
            'default' => '',
        ],
        //'unique_keys' => ['post_hash']
    ],
    'myshowcase_comments_history' => [
        'comment_history_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'public_id' => [
            'type' => 'VARCHAR',
            'size' => SETTINGS['slugLength'],
            'unique_key' => true
        ],
        'comment_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 1
        ],
        'update_dateline' => [
            'type' => 'DATETIME',
        ],
        'edit_user_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'update_note' => [
            'type' => 'VARCHAR',
            'size' => 150,
            'default' => ''
        ],
        'ipaddress' => [
            'type' => 'VARBINARY',
            'size' => 16,
            'default' => ''
        ],
        'message' => [
            'type' => 'TEXT',
            'null' => true
        ],
        'status' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1
        ],
    ],
    'myshowcase_config' => [
        'showcase_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'collection_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'general',
            'input_type' => FormTypes::SelectCollection,
        ],
        'name' => [
            'type' => 'VARCHAR',
            'size' => 50,
            'default' => '',
            'category' => 'general',
            'input_type' => FormTypes::Text,
        ],
        'description' => [
            'type' => 'VARCHAR',
            'size' => 255,
            'default' => '',
            'category' => 'general',
            'input_type' => FormTypes::Text,
        ],
        'route_identifier' => [
            'type' => 'VARCHAR',
            'size' => 50,
            'default' => '',
            'category' => 'general',
            'input_type' => FormTypes::Text,
        ],
        'showcase_url' => [
            'type' => 'VARCHAR',
            'size' => 255,
            'default' => '',
            'category' => 'general',
            'input_type' => FormTypes::Text,
        ],
        'url_mode' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'general',
            'input_type' => FormTypes::SelectUrlMode,
        ],
        'password' => [
            'type' => 'VARCHAR',
            'size' => 255,
            'default' => '',
            'category' => 'general',
            'input_type' => FormTypes::Text,
        ],
        'password_minutes_interval' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 15,
            'category' => 'general',
            'input_type' => FormTypes::Number,
        ],
        'password_ip_check' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'general',
            'input_type' => FormTypes::YesNo,
        ],
        'custom_theme_force' => [ // if force & no custom theme selected, force default theme
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'general',
            'input_type' => FormTypes::YesNo,
        ],
        'custom_theme_id' => [
            'type' => 'VARCHAR',
            'size' => 10,
            'default' => '',
            'category' => 'general',
            'input_type' => FormTypes::SelectTheme,
        ],
        'custom_template_prefix' => [
            'type' => 'VARCHAR',
            'size' => 50,
            'default' => '',
            'category' => 'general',
            'input_type' => FormTypes::SelectTemplateSet,
        ],
        'custom_language_prefix' => [
            'type' => 'VARCHAR',
            'size' => 50,
            'default' => '',
            'category' => 'general',
            'input_type' => FormTypes::SelectLanguageSet,
        ],
        'rules_type' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'general',
            'input_type' => FormTypes::SelectRulesType,
        ],
        'rules_title' => [
            'type' => 'VARCHAR',
            'size' => 200,
            'default' => '',
            'category' => 'general',
            'input_type' => FormTypes::Text,
        ],
        'rules_content' => [
            'type' => 'VARCHAR',
            'size' => 5535,
            'default' => '',
            'category' => 'general',
            'input_type' => FormTypes::TextArea,
            'max' => 65535,
        ],
        'is_enabled' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'general',
            'input_type' => FormTypes::YesNo,
        ],
        'display_order' => [ // mean to be useful for building a header link, etc
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'general',
            'input_type' => FormTypes::Number,
            'max' => 4294967295,
        ],
        'main_display_moderators' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'main',
            'input_type' => FormTypes::YesNo,
        ],
        'main_display_users_browsing' => [ // 'showforumviewing'
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'main',
            'input_type' => FormTypes::YesNo,
        ],
        'main_per_page' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 10,
            'category' => 'main',
            'input_type' => FormTypes::Number,
            'class' => 'field150',
            'max' => 255,
        ],
        // Days after creation (dateline) before the task hard-deletes the entry; 0 = off. Soft-deleted and unapproved entries age out too.
        'main_prune_age' => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'main',
            'input_type' => FormTypes::Number,
            'class' => 'field150',
            'max' => 3650,
        ],
        'main_filter_force_field' => [ // force view entries by uid, etc
            'type' => 'VARCHAR',
            'size' => 10,
            'default' => '',
            'category' => 'main',
            'input_type' => FormTypes::SelectFilterField,
        ],
        'main_sort_default_field' => [
            'type' => 'VARCHAR',
            'size' => 30,
            'default' => '',
            'category' => 'main',
            'input_type' => FormTypes::SelectSortField,
        ],
        'main_sort_direction' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'main',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_allow_html_in_entries' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_allow_mycode_in_entries' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_allow_smiles_in_entries' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_allow_image_code_in_entries' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_allow_video_code_in_entries' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_affects_message_length_in_entries' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_allow_html_in_comments' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_allow_mycode_in_comments' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_allow_smiles_in_comments' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_allow_image_code_in_comments' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_allow_video_code_in_comments' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_affects_message_length_in_comments' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'entries_allow_post_icons' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::YesNo,
        ],
        'entries_enable_subject' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::YesNo,
        ],
        'entries_subject_minimum_length' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::Number,
            'class' => 'field150',
            'max' => 255,
        ],
        'entries_subject_maximum_length' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 120,
            'category' => 'entries',
            'input_type' => FormTypes::Number,
            'class' => 'field150',
            'max' => 120,
        ],
        'entries_enable_message' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::YesNo,
        ],
        'entries_message_minimum_length' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::Number,
            'class' => 'field150',
            'max' => 255,
        ],
        'entries_message_maximum_length' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'entries',
            'input_type' => FormTypes::Number,
            'class' => 'field150',
            'max' => 65535,
        ],
        'entries_message_build_editor' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::YesNo,
        ],
        'entries_display_avatars' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::YesNo,
        ],
        'entries_display_profile_fields' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::YesNo,
        ],
        'entries_display_stars' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::YesNo,
        ],
        'entries_display_group_image' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::YesNo,
        ],
        'entries_display_details' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::YesNo,
        ],
        'entries_display_signatures' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::YesNo,
        ],
        'entries_display_empty_fields' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::YesNo,
        ],
        'entries_display_users_browsing' => [ // 'showforumviewing'
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::YesNo,
        ],
        'entries_display_reputations' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::YesNo,
        ],
        'entries_enable_update_notes' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'entries',
            'input_type' => FormTypes::YesNo
        ],
        'exports_per_user_maximum' => [ // stored exports a user may keep in this showcase, 0 = no limit
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 10,
            'category' => 'entries',
            'input_type' => FormTypes::Number
        ],
        'import_export_flood_seconds' => [ // seconds between two exports (and imports) of a user, 0 = no check
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 60,
            'category' => 'entries',
            'input_type' => FormTypes::Number
        ],
        'comments_enable' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::YesNo,
        ],
        'comments_enable_quick_reply' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::YesNo,
        ],
        'comments_allow_post_icons' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::YesNo,
        ],
        'comments_message_minimum_length' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::Number,
            'class' => 'field150',
            'max' => 255,
        ],
        'comments_message_maximum_length' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'comments',
            'input_type' => FormTypes::Number,
            'class' => 'field150',
            'max' => 65535,
        ],
        'comments_message_build_editor' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::YesNo,
        ],
        'comments_display_avatars' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::YesNo,
        ],
        'comments_display_profile_fields' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::YesNo,
        ],
        'comments_display_stars' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::YesNo,
        ],
        'comments_display_group_image' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::YesNo,
        ],
        'comments_display_details' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::YesNo,
        ],
        'comments_display_signatures' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::YesNo,
        ],
        'comments_display_reputations' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::YesNo,
        ],
        'comments_enable_update_notes' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::YesNo,
        ],
        'comments_per_page' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 10,
            'category' => 'comments',
            'input_type' => FormTypes::Number,
            'class' => 'field150',
            'max' => 255,
        ],
        'comments_sort_direction' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::YesNo,
        ],
        'comments_enable_quotes' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::YesNo,
        ],
        'comments_maximum_nested_quotes' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'comments',
            'input_type' => FormTypes::Number,
            'class' => 'field150',
            'max' => 255,
        ],
        'attachments_allow_in_entries' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'attachments',
            'input_type' => FormTypes::YesNo,
        ],
        'attachments_allow_in_comments' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'attachments',
            'input_type' => FormTypes::YesNo,
        ],
        'attachments_uploads_path' => [
            'type' => 'VARCHAR',
            'size' => 255,
            'default' => '',
            'category' => 'attachments',
            'input_type' => FormTypes::Text,
        ],
        'attachments_main_render' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'attachments',
            'input_type' => FormTypes::SelectAttachmentsMainRender,
        ],
        'attachments_main_render_as_lightbox' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'attachments',
            'input_type' => FormTypes::YesNo,
        ],
        'attachments_enable_embeds' => [ // allow using attachments from other entries
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'attachments',
            'input_type' => FormTypes::YesNo,
        ],
        'attachments_watermark_file' => [
            'type' => 'VARCHAR',
            'null' => true,
            'size' => 50,
            'default' => '',
            'category' => 'attachments',
            'input_type' => FormTypes::Text,
        ],
        'attachments_watermark_location' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'attachments',
            'input_type' => FormTypes::SelectWatermarkLocation,
            'form_function' => '\MyShowcase\Plugin\Functions\generateWatermarkLocationsSelectArray',
        ],
        'attachments_thumbnails_width' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 200,
            'category' => 'attachments',
            'input_type' => FormTypes::Number,
            'class' => 'field150',
            'max' => 255,
        ],
        'attachments_thumbnails_height' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 200,
            'category' => 'attachments',
            'input_type' => FormTypes::Number,
            'class' => 'field150',
            'max' => 255,
        ],
        'attachments_display_type' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'attachments',
            'input_type' => FormTypes::SelectAttachmentsDisplayType,
        ],
        'subscriptions_enable' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'subscriptions',
            'input_type' => FormTypes::YesNo,
        ],
        'subscriptions_message_length' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 255,
            'category' => 'subscriptions',
            'input_type' => FormTypes::Number,
            'class' => 'field150',
            'max' => 255,
        ],
        'folders_enabled' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'folders',
            'input_type' => FormTypes::YesNo,
        ],
        'folders_label_singular' => [
            'type' => 'VARCHAR',
            'size' => 50,
            'default' => '',
            'category' => 'folders',
            'input_type' => FormTypes::Text,
        ],
        'folders_label_plural' => [
            'type' => 'VARCHAR',
            'size' => 50,
            'default' => '',
            'category' => 'folders',
            'input_type' => FormTypes::Text,
        ],
        'folders_multiple_membership' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'folders',
            'input_type' => FormTypes::YesNo,
        ],
        'folders_max_per_user' => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'folders',
            'input_type' => FormTypes::Number,
            'max' => 65535,
        ],
        // Written only by the JSON sync engine, never by an ACP form (no category or input_type on purpose).
        'json_file' => [
            'type' => 'VARCHAR',
            'size' => 255,
            'default' => '',
        ],
        'json_version' => [
            'type' => 'VARCHAR',
            'size' => 20,
            'default' => '',
        ],
        'json_synced_at' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'json_hash' => [
            'type' => 'VARCHAR',
            'size' => 64,
            'default' => '',
        ],
    ],
    'myshowcase_access_logs' => [
        'access_log_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'showcase_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'user_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'dateline' => [
            'type' => 'DATETIME',
        ],
        'is_valid' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 1,
        ],
        'ipaddress' => [
            'type' => 'VARBINARY',
            'size' => 16,
            'default' => '',
        ],
    ],
    'myshowcase_collections' => [
        'collection_id' => [ // the column is already named collection_id (the old TODO to rename it is closed)
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'name' => [
            'type' => 'VARCHAR',
            'size' => 50,
            'default' => ''
        ],
        // Written only by the JSON sync engine, never by an ACP form (no category or input_type on purpose).
        'json_file' => [
            'type' => 'VARCHAR',
            'size' => 255,
            'default' => '',
        ],
        'json_version' => [
            'type' => 'VARCHAR',
            'size' => 20,
            'default' => '',
        ],
        'json_synced_at' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'json_hash' => [
            'type' => 'VARCHAR',
            'size' => 64,
            'default' => '',
        ],
        'feature_flags' => [
            'type' => 'TEXT',
            'null' => true,
        ],
    ],
    'myshowcase_permissions' => [
        'permission_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'showcase_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'group_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'moderator_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'user_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        UserPermissions::MainCanView => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        UserPermissions::MainRequireCaptcha => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanView => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        UserPermissions::EntriesCanViewOnlyOwn => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanViewUnapproved => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        UserPermissions::EntriesCanViewDeleted => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanPost => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanUpdate => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::ParserAllowHtmlInEntries => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanOpen => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanClose => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanSticky => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanUnstick => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanApprove => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanUnapprove => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanCopy => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanSoftDelete => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanRestore => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanDelete => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanExport => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanImport => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesCanViewDeletionNotices => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        UserPermissions::EntriesModerateNew => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesModerateUpdates => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesLimitViewAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesLimitViewInterval => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesLimitViewIntervalAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesLimitPostAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesLimitPostInterval => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesLimitPostIntervalAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesReputationLimitAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesReputationLimitInterval => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesReputationLimitIntervalAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::EntriesFloodTime => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 60,
        ],
        UserPermissions::CommentsCanView => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        UserPermissions::CommentsCanViewOnlyOwn => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsCanViewUnapproved => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        UserPermissions::CommentsCanViewDeleted => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsCanPost => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsCanPostInClosedEntries => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsCanUpdate => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::ParserAllowHtmlInComments => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsCanApprove => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsCanUnapprove => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsCanMove => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsCanSoftDelete => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsCanRestore => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsCanDelete => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsCanViewDeletionNotices => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        UserPermissions::CommentsModerateNew => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsModerateUpdates => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsLimitPostAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsLimitPostInterval => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsLimitPostIntervalAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsReputationLimitAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsReputationLimitInterval => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsReputationLimitIntervalAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CommentsFloodTime => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 60,
        ],
        UserPermissions::AttachmentsCanView => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        UserPermissions::AttachmentsCanViewOnlyOwn => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsCanViewUnapproved => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        UserPermissions::AttachmentsCanViewDeleted => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsCanUpload => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsCanDownload => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        UserPermissions::AttachmentsCanUpdate => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsCanApprove => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsCanUnapprove => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsCanSoftDelete => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsCanRestore => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsCanDelete => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsCanViewDeletionNotices => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        UserPermissions::AttachmentsModerateNew => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsModerateUpdates => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsLimitUploadAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsLimitUploadInterval => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsLimitUploadIntervalAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsLimitUploadQuotaAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsLimitUploadQuotaInterval => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsLimitUploadQuotaIntervalAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsLimitDownloadAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsLimitDownloadInterval => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsLimitDownloadIntervalAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsLimitDownloadQuotaAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsLimitDownloadQuotaInterval => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsLimitDownloadQuotaIntervalAmount => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsLimitPerEntry => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsLimitPerComment => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsUploadFloodTime => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsDownloadFloodTime => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsQuota => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::AttachmentsWaterMarkImages => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CanSearchEntries => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        UserPermissions::CanSearchComments => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        UserPermissions::CanSearchAttachments => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        UserPermissions::CanViewIPs => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CanUseCustomModerationTools => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CanManageReports => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CanManageLogs => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CanBypassDownloadLimits => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::CanBypassModeration => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::FoldersCanCreate => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::FoldersCanAddOthersEntries => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        UserPermissions::FoldersCanSetPassword => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        //'unique_keys' => ['showcase_group_user_id' => ['showcase_id', 'group_id', 'user_id']],
    ],
    'myshowcase_moderators' => [
        'moderator_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'showcase_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'user_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'group_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        ModeratorPermissions::EntriesCanView => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        ModeratorPermissions::CanManageComments => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        ModeratorPermissions::FoldersCanManage => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        //'unique_keys' => ['id_uid_isgroup' => ['showcase_id', 'showcasuser_ide_id', 'group_id']]
    ],
    'myshowcase_fields' => [
        'field_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'collection_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'field_key' => [
            'type' => 'VARCHAR',
            'size' => 30,
            'default' => '',
            'input_type' => FormTypes::Text,
            'formRequired' => true,
        ],
        'field_label' => [
            'type' => 'VARCHAR',
            'size' => 30,
            'default' => '',
            'input_type' => FormTypes::Text,
        ],
        'placeholder' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
            'input_type' => FormTypes::Text,
        ],
        'description' => [
            'type' => 'VARCHAR',
            'size' => 250,
            'default' => '',
            'input_type' => FormTypes::Text,
        ],
        'html_type' => [
            'type' => 'VARCHAR',
            'size' => 15,
            'default' => '',
            'input_type' => FormTypes::Select,
            'formFunction' => '\MyShowcase\Plugin\Functions\fieldHtmlTypes',
        ],
        'field_type' => [
            'type' => 'VARCHAR',
            'size' => 10,
            'default' => '',
            'input_type' => FormTypes::Select,
            'formFunction' => '\MyShowcase\Plugin\Functions\fieldTypesGet',
        ],
        'file_capture' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::Select,
            'formFunction' => '\MyShowcase\Plugin\Functions\fileCaptureTypes',
        ],
        'allow_multiple_values' => [//checkbox, select, text area new line, text box comma
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::YesNo,
        ],
        // The file extensions a file field takes, comma separated (decision D199); empty takes every type of the showcase.
        'file_types' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
            'input_type' => FormTypes::Text,
        ],
        'regular_expression' => [
            'type' => 'VARCHAR',
            'size' => 500,
            'default' => '',
            'input_type' => FormTypes::Text,
        ],
        'input_pattern' => [
            'type' => 'VARCHAR',
            'size' => 500,
            'default' => '',
            'input_type' => FormTypes::Text,
        ],
        'display_in_create_update_page' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'input_type' => FormTypes::YesNo,
        ],
        'display_in_view_page' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'input_type' => FormTypes::YesNo,
        ],
        'display_in_main_page' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'input_type' => FormTypes::YesNo,
        ],
        'minimum_length' => [
            'type' => 'MEDIUMINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::Number,
        ],
        'maximum_length' => [
            'type' => 'MEDIUMINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::Number,
        ],
        'minimum_size' => [
            'type' => 'MEDIUMINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::Number,
        ],
        'maximum_size' => [
            'type' => 'MEDIUMINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::Number,
        ],
        'minimum_value' => [
            'type' => 'VARCHAR',
            'size' => 32,
            'default' => '',
            'input_type' => FormTypes::Text,
        ],
        'maximum_value' => [
            'type' => 'VARCHAR',
            'size' => 32,
            'default' => '',
            'input_type' => FormTypes::Text,
        ],
        'step_size' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::Number,
        ],
        'input_size' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::Number,
        ],
        'allowed_groups_fill' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
            'input_type' => FormTypes::SelectMultipleGroups,
            'formMultiple' => true,
        ],
        'allowed_groups_view' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
            'input_type' => FormTypes::SelectMultipleGroups,
            'formMultiple' => true,
        ],
        'default_value' => [
            'type' => 'VARCHAR',
            'size' => 250,
            'default' => '',
            'input_type' => FormTypes::Text,
        ],
        'default_type' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::Select,
            'formFunction' => '\MyShowcase\Plugin\Functions\fieldDefaultTypes',
        ],
        'display_order' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            //'input_type' => FormTypes::Number,
        ],
        'render_order' => [
            'unsigned' => true,
            'type' => 'TINYINT',
            'default' => 0,
            //'input_type' => FormTypes::Number,
        ],
        'format' => [
            'type' => 'VARCHAR',
            'size' => 10,
            'default' => 0,
            'input_type' => FormTypes::Select,
            'formFunction' => '\MyShowcase\Plugin\Functions\formatTypes',
        ],
        'filter_on_save' => [ //uuid, etc
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::Select,
            'formFunction' => '\MyShowcase\Plugin\Functions\filterTypes',
        ],
        'is_enabled' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'quick_setting' => true,
        ],
        'is_required' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            //'input_type' => FormTypes::YesNo,
            'quick_setting' => true,
        ],
        'parser_enable' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            //'input_type' => FormTypes::YesNo,
            'quick_setting' => true,
        ],
        'parser_allow_html' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_allow_mycode' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_allow_smiles' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_allow_image_code' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_allow_video_code' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'parser_affects_message_length' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'category' => 'parser',
            'input_type' => FormTypes::YesNo,
        ],
        'enable_search' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::YesNo,
        ],
        'enable_slug' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::YesNo,
        ],
        'enable_subject' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::YesNo,
        ],
        'enable_description' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::YesNo,
        ],
        'enable_editor' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::YesNo,
        ],
        'read_only' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::YesNo,
        ],
        // Written only by the JSON sync engine, never by an ACP form (no category or input_type on purpose).
        'json_file' => [
            'type' => 'VARCHAR',
            'size' => 255,
            'default' => '',
        ],
        'json_version' => [
            'type' => 'VARCHAR',
            'size' => 20,
            'default' => '',
        ],
        'json_synced_at' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'json_hash' => [
            'type' => 'VARCHAR',
            'size' => 64,
            'default' => '',
        ],
        'unique_keys' => ['set_field_name' => ['collection_id', 'field_key']]
        //'unique_keys' => ['setid_fid' => ['collection_id', 'field_id']]
    ],
    'myshowcase_field_data' => [
        'field_data_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'collection_id' => [
            'type' => 'INT',
            'unsigned' => true,
        ],
        'field_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'field_key' => [
            'type' => 'VARCHAR',
            'size' => 30,
            'default' => '',
            //'unique_keys' => true,
        ],
        'value_id' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => 0,
            'input_type' => FormTypes::Text,
        ],
        'value' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
            'input_type' => FormTypes::Text,
        ],
        'display_style' => [
            'type' => 'VARCHAR',
            'size' => 200,
            'default' => '',
            'input_type' => FormTypes::Text,
        ],
        'display_order' => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
            'input_type' => FormTypes::Number
        ],
        'metadata' => [
            'type' => 'TEXT',
            'null' => true,
        ],
        'allowed_groups_fill' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
            'input_type' => FormTypes::SelectMultipleGroups,
            'formMultiple' => true,
        ],
        'allowed_groups_view' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
            'input_type' => FormTypes::SelectMultipleGroups,
            'formMultiple' => true,
        ],
        //'unique_keys' => ['set_field_value_id' => ['collection_id', 'field_id', 'value_id']]
    ],
    // The selected values of a multiple-choice field (decision D61): one row per entry and value, the authority of the
    // values. The entry column of the field holds a derived cache of the same values, written in the same transaction.
    'myshowcase_folders' => [
        'folder_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true,
        ],
        'public_id' => [
            'type' => 'VARCHAR',
            'size' => SETTINGS['slugLength'],
            'unique_key' => true,
        ],
        'showcase_id' => [
            'type' => 'INT',
            'unsigned' => true,
        ],
        'user_id' => [
            'type' => 'INT',
            'unsigned' => true,
        ],
        'name' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
        ],
        'description' => [
            'type' => 'VARCHAR',
            'size' => 500,
            'default' => '',
        ],
        'visibility' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        'password' => [
            'type' => 'VARCHAR',
            'size' => 255,
            'default' => '',
        ],
        'display_order' => [
            'type' => 'INT',
            'default' => 0,
        ],
        'dateline' => [
            'type' => 'DATETIME',
        ],
        'update_dateline' => [
            'type' => 'DATETIME',
            'null' => true,
        ],
        'keys' => [
            'folder_owner_order' => ['showcase_id', 'user_id', 'display_order'],
            'folder_user_id' => ['user_id'],
        ],
    ],
    'myshowcase_folder_entries' => [
        'folder_entry_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true,
        ],
        'folder_id' => [
            'type' => 'INT',
            'unsigned' => true,
        ],
        'entry_id' => [
            'type' => 'INT',
            'unsigned' => true,
        ],
        'display_order' => [
            'type' => 'INT',
            'default' => 0,
        ],
        'dateline' => [
            'type' => 'DATETIME',
        ],
        'unique_keys' => [
            'folder_entry_uq' => ['folder_id', 'entry_id'],
        ],
        'keys' => [
            'folder_entry_entry' => ['entry_id'],
        ],
    ],
    'myshowcase_field_values' => [
        'field_value_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'showcase_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'entry_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'field_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'value_id' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
        ],
        'display_order' => [
            'type' => 'SMALLINT',
            'unsigned' => true,
            'default' => 0,
        ],
        'unique_keys' => ['entry_field_value' => ['showcase_id', 'entry_id', 'field_id', 'value_id']],
        'keys' => ['field_value_lookup' => ['field_id', 'value_id', 'showcase_id']],
    ],
    'myshowcase_releases' => [
        'release_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true,
        ],
        'showcase_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'entry_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'version' => [
            'type' => 'VARCHAR',
            'size' => 40,
            'default' => '',
        ],
        'changelog' => [
            'type' => 'TEXT',
            'null' => true,
        ],
        'status' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        'is_draft' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        'is_archived' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        'published_at' => [
            'type' => 'DATETIME',
            'null' => true,
        ],
        'dateline' => [
            'type' => 'DATETIME',
        ],
        'user_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'downloads' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'ipaddress' => [
            'type' => 'VARBINARY',
            'size' => 16,
            'default' => '',
        ],
        'unique_keys' => ['showcase_entry_version' => ['showcase_id', 'entry_id', 'version']],
        'keys' => ['entry_release_list' => ['entry_id', 'is_draft', 'is_archived', 'published_at']],
    ],
    'myshowcase_logs' => [
        'log_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'showcase_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'type_id' => [ // entry, comment, attachment
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'unique_id' => [
            'type' => 'INT',
            'unsigned' => true
        ],
        'user_id' => [
            'type' => 'INT',
            'unsigned' => true
        ],
        'log_time' => [
            'type' => 'DATETIME',
        ],
        'log_data' => [ // comments old message, etc
            'type' => 'VARCHAR',
            'size' => 5535,
            'default' => '',
        ],
    ],
    // Entries exports: one row per file stored for its creator (design doc, section 5).
    'myshowcase_exports' => [
        'export_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'showcase_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'collection_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'user_id' => [ // the creator, the only user who can see the export
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'created_at' => [
            'type' => 'DATETIME',
        ],
        'file_name' => [ // name on disk, see ExportsStorage
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
            'unique_key' => true
        ],
        'file_size' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'file_hash' => [ // SHA-256 of the file
            'type' => 'VARCHAR',
            'size' => 64,
            'default' => '',
        ],
        'entry_count' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'entry_limit' => [ // rule: the limit asked for, 0 = as many as the cap allows
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'order_by' => [ // rule: sort column or field key
            'type' => 'VARCHAR',
            'size' => 30,
            'default' => '',
        ],
        'order_direction' => [ // rule: asc or desc
            'type' => 'VARCHAR',
            'size' => 4,
            'default' => '',
        ],
        'selected_fields' => [ // rule: comma separated field keys
            'type' => 'VARCHAR',
            'size' => 1000,
            'default' => '',
        ],
        'rules' => [ // rule: the complete rules of the file header as JSON
            'type' => 'TEXT',
            'null' => true,
        ],
        'plugin_version' => [
            'type' => 'VARCHAR',
            'size' => 20,
            'default' => '',
        ],
        'file_deleted' => [ // the file was removed by the retention task; the row stays as history
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0
        ],
        'keys' => ['user_showcase_created' => ['user_id', 'showcase_id', 'created_at']],
    ],
    'myshowcase_reads' => [
        'showcase_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'entry_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'user_id' => [
            'type' => 'INT',
            'unsigned' => true
        ],
        'dateline' => [
            'type' => 'DATETIME',
        ],
    ],
];
// todo, Extra Forum Permissions integration
// todo, integrate with ougc Online Users List
// todo, attachment display type, thumbnail_name, full, link

const FIELDS_DATA = [
    'usergroups' => [
    ],
    'attachtypes' => [
        'myshowcase_ids' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
        ],
        'myshowcase_image_minimum_dimensions' => [
            'type' => 'VARCHAR',
            'size' => 20,
            'null' => true
        ],
        'myshowcase_image_maximum_dimensions' => [
            'type' => 'VARCHAR',
            'size' => 20,
            'null' => true
        ],
    ],
    'reputation' => [
        'showcase_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 1
        ],
        'entry_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 1
        ],
    ],
];

// todo, general settings
// maximum entry subject
// maximum comment length
// enable entry length

// todo, collection settings
// limit files per field
// watermark images
// generate thumbnails

// todo, display a notice for unapproved entries/comments/attachments

// todo, add field setting to order entries by (i.e: sticky)
// todo, add field setting to block entries by (i.e: closed)
// todo, add field setting to record changes by (i.e: history)
// todo, add field setting to search fields data (i.e: enable_search)
// todo, DVZ Stream
// todo, NewPoints integration, income,
// integrate to AdRem
// todo, users see own unapproved content
// todo, build Pages menu as if inside a showcase (add_breadcrum, force theme, etc)
// ougc Private Threads integration
const DATA_TABLE_STRUCTURE = [
    'myshowcase_data' => [
        'entry_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true,
        ],
        'public_id' => [
            'type' => 'VARCHAR',
            'size' => SETTINGS['slugLength'],
            'unique_key' => true,
        ],
        'entry_slug_custom' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
        ],
        'post_hash' => [
            'type' => 'VARCHAR',
            'size' => SETTINGS['slugLength'],
            'default' => '',
        ],
        'user_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'username' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
        ],
        'subject' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
            'enable_search' => true,
        ],
        'message' => [
            'type' => 'TEXT',
            'null' => true,
            'enable_search' => true,
        ],
        'icon_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'dateline' => [
            'type' => 'DATETIME',
        ],
        'status' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        'is_closed' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        'is_sticky' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        'views' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'comments_awaiting' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'comments_approved' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'comments_deleted' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'attachments_awaiting' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'attachments_approved' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'attachments_deleted' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'update_dateline' => [
            'type' => 'DATETIME',
        ],
        'edit_user_id' => [ // todo, should be entry_history_id
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0,
        ],
        'update_note' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
        ],
        'last_comment_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'last_comment_user_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'last_comment_username' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
        ],
        'allow_signature' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1,
        ],
        'disable_smilies' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0,
        ],
        'ipaddress' => [
            'type' => 'VARBINARY',
            'size' => 16,
            'default' => '',
        ],
        //'unique_keys' => ['entry_slug_custom' => 'entry_slug_custom']
        //'unique_keys' => ['post_hash']
    ],
    'myshowcase_data_history' => [
        'entry_history_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'auto_increment' => true,
            'primary_key' => true
        ],
        'public_id' => [
            'type' => 'VARCHAR',
            'size' => SETTINGS['slugLength'],
            'unique_key' => true
        ],
        'entry_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'update_dateline' => [
            'type' => 'DATETIME',
        ],
        'edit_user_id' => [
            'type' => 'INT',
            'unsigned' => true,
            'default' => 0
        ],
        'entry_slug_custom' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
        ],
        'subject' => [
            'type' => 'VARCHAR',
            'size' => 120,
            'default' => '',
        ],
        'is_closed' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 0
        ],
        'is_sticky' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1
        ],
        'status' => [
            'type' => 'TINYINT',
            'unsigned' => true,
            'default' => 1
        ],
        'ipaddress' => [
            'type' => 'VARBINARY',
            'size' => 16,
            'default' => ''
        ],
    ],
];