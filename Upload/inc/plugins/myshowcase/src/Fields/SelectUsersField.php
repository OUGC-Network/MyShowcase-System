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

namespace MyShowcase\Fields;

use MyBB;
use MyShowcase\Collection\Collection;
use MyShowcase\Entity\EntryEntity;
use MyShowcase\Repository\AttachmentsRepository;
use MyShowcase\Service\AttachmentsManager;

class SelectUsersField implements FieldsInterface
{
    use FieldTrait;
    use MultipleFieldTrait;

    public function __construct(
        public readonly array $field_definition,
        protected string $field_value = '',
        public string $multipleSeparator = ',',
        public string $multipleConcatenator = ', ',
    ) {
        $this->attachments = new Collection();

        $this->selectable_values = new Collection();
    }

    public function valuesBuild(
        AttachmentsManager $attachments_manager,
        AttachmentsRepository $attachments_repository,
        EntryEntity $entry,
        int $collection_id,
        array $input = []
    ): void {
        $this->user_value = $this->user_value_display = '';

        if ($this->field_value === '') {
            return;
        }

        $labels = [];

        foreach ($this->valuesList() as $value) {
            if (preg_match('/^\d+$/', (string)$value) !== 1) {
                continue;
            }

            $user = get_user((int)$value);

            if (!is_array($user) || empty($user['uid'])) {
                continue;
            }

            $labels[] = htmlspecialchars_uni((string)$user['username']);
        }

        $this->user_value = implode($this->multipleConcatenator, $labels);
        $this->user_value_display = $this->user_value;
    }
}