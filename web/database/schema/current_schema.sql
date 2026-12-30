SET @OLD_FOREIGN_KEY_CHECKS = @@FOREIGN_KEY_CHECKS;

SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE `announcements` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `category` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'トップのお知らせ種別',
  `title` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `body` text COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'プレーンテキスト',
  `published_at` datetime DEFAULT NULL COMMENT '公開日時（日本時間）。NULLは下書き',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `announcements_published_at_id_index` (`published_at`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `blessing_reward_items` (
  `threshold` smallint(5) unsigned NOT NULL,
  `item_id` bigint(20) unsigned NOT NULL,
  `quantity` smallint(5) unsigned NOT NULL,
  `position` smallint(5) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`threshold`,`item_id`),
  KEY `blessing_reward_items_item_id_foreign` (`item_id`),
  CONSTRAINT `blessing_reward_items_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`),
  CONSTRAINT `blessing_reward_items_threshold_foreign` FOREIGN KEY (`threshold`) REFERENCES `blessing_rewards` (`threshold`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `blessing_rewards` (
  `threshold` smallint(5) unsigned NOT NULL COMMENT '祝福1種類ごとの累計獲得数',
  `coins` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '祝福の種類・段階ごとに付与する無償コイン',
  PRIMARY KEY (`threshold`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `boss_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `village_id` bigint(20) unsigned NOT NULL,
  `rules` json NOT NULL,
  `visible_at` bigint(20) unsigned NOT NULL,
  `starts_at` bigint(20) unsigned NOT NULL,
  `ends_at` bigint(20) unsigned NOT NULL,
  `period` int(10) unsigned NOT NULL,
  `hp` int(10) unsigned NOT NULL,
  `next_at` bigint(20) unsigned DEFAULT NULL,
  `ended_at` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `boss_events_village_id_ended_at_ends_at_index` (`village_id`,`ended_at`,`ends_at`),
  KEY `boss_events_ended_at_visible_at_index` (`ended_at`,`visible_at`),
  KEY `boss_events_next_at_index` (`next_at`),
  CONSTRAINT `boss_events_village_id_foreign` FOREIGN KEY (`village_id`) REFERENCES `villages` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `boss_messages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `body` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sent_at` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `boss_messages_user_id_foreign` (`user_id`),
  KEY `boss_messages_event_id_id_index` (`event_id`,`id`),
  CONSTRAINT `boss_messages_event_id_foreign` FOREIGN KEY (`event_id`) REFERENCES `boss_events` (`id`),
  CONSTRAINT `boss_messages_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `boss_payouts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `rewards` json DEFAULT NULL,
  `paid_at` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `boss_payouts_event_id_user_id_unique` (`event_id`,`user_id`),
  KEY `boss_payouts_user_id_foreign` (`user_id`),
  KEY `boss_payouts_paid_at_index` (`paid_at`),
  CONSTRAINT `boss_payouts_event_id_foreign` FOREIGN KEY (`event_id`) REFERENCES `boss_events` (`id`),
  CONSTRAINT `boss_payouts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `boss_rounds` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_id` bigint(20) unsigned NOT NULL,
  `scheduled_at` bigint(20) unsigned NOT NULL,
  `result` json NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `boss_rounds_event_id_scheduled_at_unique` (`event_id`,`scheduled_at`),
  CONSTRAINT `boss_rounds_event_id_foreign` FOREIGN KEY (`event_id`) REFERENCES `boss_events` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `boss_sorties` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `character_id` bigint(20) unsigned NOT NULL,
  `home_id` bigint(20) unsigned DEFAULT NULL,
  `reference` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stats` json NOT NULL,
  `auto_return` json DEFAULT NULL COMMENT '将来の自動帰還条件。未設定なら手動のみ',
  `sent_at` bigint(20) unsigned NOT NULL,
  `arrives_at` bigint(20) unsigned NOT NULL,
  `returns_at` bigint(20) unsigned DEFAULT NULL,
  `settled_at` bigint(20) unsigned DEFAULT NULL,
  `reason` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `lost` tinyint(1) NOT NULL DEFAULT '0',
  `hp` int(10) unsigned NOT NULL,
  `hit_limit` tinyint(3) unsigned NOT NULL,
  `revision` int(10) unsigned NOT NULL DEFAULT '0',
  `damage` int(10) unsigned NOT NULL DEFAULT '0',
  `xp` bigint(20) unsigned NOT NULL DEFAULT '0',
  `last_round` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `boss_sorties_reference_unique` (`reference`),
  KEY `boss_sorties_character_id_foreign` (`character_id`),
  KEY `boss_sorties_event_id_returns_at_arrives_at_index` (`event_id`,`returns_at`,`arrives_at`),
  KEY `boss_sorties_event_id_user_id_character_id_index` (`event_id`,`user_id`,`character_id`),
  KEY `boss_sorties_user_id_event_id_index` (`user_id`,`event_id`),
  KEY `boss_sorties_settled_at_returns_at_index` (`settled_at`,`returns_at`),
  KEY `boss_sorties_home_id_index` (`home_id`),
  CONSTRAINT `boss_sorties_character_id_foreign` FOREIGN KEY (`character_id`) REFERENCES `characters` (`id`),
  CONSTRAINT `boss_sorties_event_id_foreign` FOREIGN KEY (`event_id`) REFERENCES `boss_events` (`id`),
  CONSTRAINT `boss_sorties_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `boss_templates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `boss_code` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `settings` json NOT NULL COMMENT '編集可能な予約条件・強さ・提供割合のみ。日時と場所は省略可',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `boss_templates_boss_code_name_unique` (`boss_code`,`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cache` (
  `key` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'キャッシュキー。',
  `value` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'シリアライズしたキャッシュ値。',
  `expiration` bigint(20) NOT NULL COMMENT 'キャッシュの有効期限。Unix時刻の秒。',
  PRIMARY KEY (`key`),
  KEY `cache_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='LaravelのDBキャッシュ。キーごとに値と期限を保持する。';

CREATE TABLE `cache_locks` (
  `key` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ロックの識別キー。',
  `owner` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ロックの所有者を識別するトークン。',
  `expiration` bigint(20) NOT NULL COMMENT 'ロックの有効期限。Unix時刻の秒。',
  PRIMARY KEY (`key`),
  KEY `cache_locks_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='LaravelのDBキャッシュを使った排他ロック。';

CREATE TABLE `character_equipment` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `character_id` bigint(20) unsigned NOT NULL COMMENT '装着中の妖精ID',
  `slot_code` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '使用中の装備部位',
  `item_id` bigint(20) unsigned NOT NULL COMMENT '倉庫から移した装備品ID',
  PRIMARY KEY (`id`),
  UNIQUE KEY `character_equipment_character_id_slot_code_unique` (`character_id`,`slot_code`),
  KEY `character_equipment_item_id_slot_code_foreign` (`item_id`,`slot_code`),
  CONSTRAINT `character_equipment_character_id_foreign` FOREIGN KEY (`character_id`) REFERENCES `characters` (`id`) ON DELETE CASCADE,
  CONSTRAINT `character_equipment_item_id_slot_code_foreign` FOREIGN KEY (`item_id`, `slot_code`) REFERENCES `equipment_definitions` (`item_id`, `slot_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='妖精が装着している現物。1部位につき1個。';

CREATE TABLE `character_exp_awards` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `character_id` bigint(20) unsigned NOT NULL,
  `source` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source_id` bigint(20) unsigned NOT NULL,
  `amount` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `character_exp_awards_character_id_source_source_id_unique` (`character_id`,`source`,`source_id`),
  CONSTRAINT `character_exp_awards_character_id_foreign` FOREIGN KEY (`character_id`) REFERENCES `characters` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `character_harvests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `character_id` bigint(20) unsigned NOT NULL,
  `sequence` bigint(20) unsigned NOT NULL,
  `village_id` bigint(20) unsigned NOT NULL,
  `bell_code` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rewards` json NOT NULL COMMENT '確定した品目・個数。再送しても抽選し直さない',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `character_harvests_character_id_sequence_unique` (`character_id`,`sequence`),
  KEY `character_harvests_village_id_foreign` (`village_id`),
  CONSTRAINT `character_harvests_character_id_foreign` FOREIGN KEY (`character_id`) REFERENCES `characters` (`id`) ON DELETE CASCADE,
  CONSTRAINT `character_harvests_village_id_foreign` FOREIGN KEY (`village_id`) REFERENCES `villages` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `character_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `character_id` bigint(20) unsigned NOT NULL COMMENT '所有妖精ID',
  `item_id` bigint(20) unsigned NOT NULL COMMENT '保管する品目ID',
  `quantity` bigint(20) unsigned NOT NULL COMMENT '所持個数。残数0で行を削除',
  PRIMARY KEY (`id`),
  UNIQUE KEY `character_items_character_id_item_id_unique` (`character_id`,`item_id`),
  KEY `character_items_item_id_foreign` (`item_id`),
  CONSTRAINT `character_items_character_id_foreign` FOREIGN KEY (`character_id`) REFERENCES `characters` (`id`) ON DELETE CASCADE,
  CONSTRAINT `character_items_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='妖精のカバンの品目別所持数。重量は個数×単体重量で集計。';

CREATE TABLE `characters` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT 'キャラクター内部ID（DB内の関連付け用）',
  `user_id` bigint(20) unsigned NOT NULL COMMENT '所有ユーザーID（users.id）',
  `village_id` bigint(20) unsigned NOT NULL COMMENT '妖精の滞在村ID（villages.id）。ユーザー所属村users.village_idとは別',
  `slot` tinyint(3) unsigned NOT NULL DEFAULT '1' COMMENT '妖精の所有枠番号（1～10）',
  `name` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '妖精の表示名。購入後の選択待ちはNULL',
  `specialty` tinyint(3) unsigned DEFAULT NULL COMMENT '得意分野。1=狩猟、2=採集、NULL=購入後の選択待ち',
  `avatar` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'キャラクター画像のパス。NULLなら既定画像',
  `level` int(10) unsigned NOT NULL DEFAULT '1' COMMENT '妖精の現在レベル',
  `exp` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '妖精の累計経験値',
  `created_at` timestamp NULL DEFAULT NULL COMMENT '作成日時',
  `updated_at` timestamp NULL DEFAULT NULL COMMENT '更新日時',
  `destination_village_id` bigint(20) unsigned DEFAULT NULL COMMENT '移動先の村。駐屯中はNULL',
  `departed_at` datetime DEFAULT NULL COMMENT '現在の移動の出発時刻',
  `arrives_at` datetime DEFAULT NULL COMMENT '到着予定時刻。到着処理後はNULL',
  `travel_path` json DEFAULT NULL COMMENT '出発から到着まで順に並べたH3セルID。駐屯中はNULL',
  `stationed_at` datetime DEFAULT NULL COMMENT '現在の村での駐屯開始日時。移動中・選択待ち・旧データはNULL',
  `harvest_expedition_id` bigint(20) unsigned DEFAULT NULL,
  `boss_sortie_id` bigint(20) unsigned DEFAULT NULL,
  `hp_units` int(10) unsigned DEFAULT NULL COMMENT 'HPの百分の一単位',
  `hp_since` bigint(20) unsigned DEFAULT NULL,
  `hp_revision` int(10) unsigned NOT NULL DEFAULT '0',
  `station_lost` tinyint(1) NOT NULL DEFAULT '0' COMMENT '遠征中などに駐屯地が廃村。帰着時に所属村へ戻す',
  PRIMARY KEY (`id`),
  UNIQUE KEY `characters_user_slot_unique` (`user_id`,`slot`),
  KEY `characters_destination_village_id_foreign` (`destination_village_id`),
  KEY `characters_arrives_at_index` (`arrives_at`),
  KEY `characters_stationed_order` (`village_id`,`stationed_at`,`id`),
  KEY `characters_harvest_expedition_id_foreign` (`harvest_expedition_id`),
  KEY `characters_boss_sortie_id_index` (`boss_sortie_id`),
  CONSTRAINT `characters_destination_village_id_foreign` FOREIGN KEY (`destination_village_id`) REFERENCES `villages` (`id`),
  CONSTRAINT `characters_harvest_expedition_id_foreign` FOREIGN KEY (`harvest_expedition_id`) REFERENCES `harvest_expeditions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `characters_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `characters_village_id_foreign` FOREIGN KEY (`village_id`) REFERENCES `villages` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='ユーザーが所有する妖精。滞在村・得意分野・成長を管理する。';

CREATE TABLE `chat_bans` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '茶禁レコードID',
  `user_id` bigint(20) unsigned NOT NULL COMMENT '発言禁止の対象アカウントID（キャラクター変更後も禁止）',
  `moderator_user_id` bigint(20) unsigned DEFAULT NULL COMMENT '茶禁を登録した管理者ID。自動判定ならNULL',
  `reason` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '茶禁理由（管理用）',
  `expires_at` datetime DEFAULT NULL COMMENT '茶禁終了日時。NULLは無期限。早期解除は現在日時に更新',
  `created_at` timestamp NULL DEFAULT NULL COMMENT '茶禁登録日時',
  `updated_at` timestamp NULL DEFAULT NULL COMMENT '最終更新日時（解除操作による期限変更時も更新）',
  PRIMARY KEY (`id`),
  KEY `chat_bans_moderator_user_id_foreign` (`moderator_user_id`),
  KEY `cb_active_user_idx` (`user_id`,`expires_at`),
  CONSTRAINT `chat_bans_moderator_user_id_foreign` FOREIGN KEY (`moderator_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chat_bans_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='ユーザー単位のチャット送信制限。';

CREATE TABLE `chat_locations` (
  `user_id` bigint(20) unsigned NOT NULL,
  `location_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '古い画面からの解除を区別する識別子',
  `cell` char(15) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '現在地のH3セル（解像度8）',
  `expires_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`),
  KEY `chat_locations_cell_expires_at_index` (`cell`,`expires_at`),
  KEY `chat_locations_expires_at_index` (`expires_at`),
  CONSTRAINT `chat_locations_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='通常チャットの受信に使う一時的な現在地';

CREATE TABLE `chat_messages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT 'チャットID。最新50件や過去履歴のカーソル取得に使用',
  `user_id` bigint(20) unsigned NOT NULL COMMENT '送信アカウントID（users.id）。茶禁・権限チェック用',
  `sender_user_text_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '送信時点のユーザー公開IDの控え',
  `type` tinyint(3) unsigned NOT NULL COMMENT '1=通常（GPS半径5マス）、2=所属村、3=全体、4=DM。旧区分の5〜8は配信しない',
  `target_id` bigint(20) unsigned DEFAULT NULL COMMENT 'チャット範囲のID（滞在村・所属村・都道府県・同盟）。DM・全体・周辺はNULL',
  `recipient_user_id` bigint(20) unsigned DEFAULT NULL COMMENT 'DMの受信アカウントID。宛先キャラクターの所有者（type=4のみ）',
  `recipient_user_text_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'DM送信時点の宛先ユーザー公開IDの控え',
  `origin_h3` char(15) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '周辺チャット送信時のH3セルID（固定解像度の16進表記）',
  `message` text COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'チャット本文。最大文字数は送信APIで検証',
  `ip_address` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '送信元IPアドレス（IPv4・IPv6対応、運営確認用）',
  `user_agent` varchar(512) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '送信時のUser-Agent（運営確認用。APIレスポンスには原則含めない）',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '送信受付日時（履歴表示・並び替えに利用）',
  `updated_at` timestamp NULL DEFAULT NULL COMMENT 'メッセージ最終更新日時',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '管理削除日時。NULLは通常表示',
  `recipient_read_at` timestamp NULL DEFAULT NULL COMMENT '個人チャットを受信者が初めて表示した日時',
  `mail_due_at` timestamp NULL DEFAULT NULL COMMENT '未読メール配信予定日時。対象外・処理済みはNULL',
  PRIMARY KEY (`id`),
  KEY `cm_scope_latest_idx` (`type`,`target_id`,`id`),
  KEY `cm_h3_latest_idx` (`type`,`origin_h3`,`id`),
  KEY `cm_dm_inbox_idx` (`type`,`recipient_user_id`,`id`),
  KEY `cm_dm_outbox_idx` (`type`,`user_id`,`id`),
  KEY `chat_messages_user_id_foreign` (`user_id`),
  KEY `chat_messages_recipient_user_id_foreign` (`recipient_user_id`),
  KEY `chat_messages_mail_due_at_index` (`mail_due_at`),
  CONSTRAINT `chat_messages_recipient_user_id_foreign` FOREIGN KEY (`recipient_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chat_messages_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='ユーザー主体のチャット履歴。種別によって範囲やDM宛先を持つ。';

CREATE TABLE `chat_normal_readers` (
  `user_id` bigint(20) unsigned NOT NULL,
  `message_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`user_id`,`message_id`),
  KEY `chat_normal_readers_message_id_foreign` (`message_id`),
  CONSTRAINT `chat_normal_readers_message_id_foreign` FOREIGN KEY (`message_id`) REFERENCES `chat_messages` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chat_normal_readers_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='通常チャットを送信時点で読める人（送信者を含む）';

CREATE TABLE `consumable_effects` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `item_id` bigint(20) unsigned NOT NULL COMMENT '消費する品目ID',
  `effect_code` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '消費効果コード',
  `value` int(11) NOT NULL COMMENT '効果量。倉庫拡張では増枠個数',
  `duration_seconds` int(10) unsigned DEFAULT NULL COMMENT '時間制ユーザー効果の有効秒数。永久拡張・収穫効果はNULL',
  PRIMARY KEY (`id`),
  UNIQUE KEY `consumable_effects_item_id_effect_code_unique` (`item_id`,`effect_code`),
  CONSTRAINT `consumable_effects_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='消費アイテムを使うと発動する効果。';

CREATE TABLE `craft_receipts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL COMMENT '製作者',
  `reference` char(36) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '操作単位の取引番号',
  `recipe_id` bigint(20) unsigned NOT NULL COMMENT '使用したレシピ',
  `item_id` bigint(20) unsigned NOT NULL COMMENT '確定時の完成品',
  `quantity` int(10) unsigned NOT NULL COMMENT '確定時の完成個数',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '製作日時',
  PRIMARY KEY (`id`),
  UNIQUE KEY `craft_receipts_user_id_reference_unique` (`user_id`,`reference`),
  KEY `craft_receipts_recipe_id_foreign` (`recipe_id`),
  KEY `craft_receipts_item_id_foreign` (`item_id`),
  CONSTRAINT `craft_receipts_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`),
  CONSTRAINT `craft_receipts_recipe_id_foreign` FOREIGN KEY (`recipe_id`) REFERENCES `craft_recipes` (`id`),
  CONSTRAINT `craft_receipts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='確定済み製作の記録。同一依頼による材料の二重消費を防ぐ';

CREATE TABLE `craft_recipe_ingredients` (
  `recipe_id` bigint(20) unsigned NOT NULL COMMENT 'レシピ',
  `item_id` bigint(20) unsigned NOT NULL COMMENT '消費する材料',
  `quantity` int(10) unsigned NOT NULL COMMENT '1回に使う個数',
  PRIMARY KEY (`recipe_id`,`item_id`),
  KEY `craft_recipe_ingredients_item_id_foreign` (`item_id`),
  CONSTRAINT `craft_recipe_ingredients_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`),
  CONSTRAINT `craft_recipe_ingredients_recipe_id_foreign` FOREIGN KEY (`recipe_id`) REFERENCES `craft_recipes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='製作に必要な品目と個数。材料は全カテゴリに対応';

CREATE TABLE `craft_recipes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'レシピの固定コード',
  `output_item_id` bigint(20) unsigned NOT NULL COMMENT '完成品',
  `output_quantity` int(10) unsigned NOT NULL DEFAULT '1' COMMENT '1回の完成数',
  PRIMARY KEY (`id`),
  UNIQUE KEY `craft_recipes_code_unique` (`code`),
  KEY `craft_recipes_output_item_id_foreign` (`output_item_id`),
  CONSTRAINT `craft_recipes_output_item_id_foreign` FOREIGN KEY (`output_item_id`) REFERENCES `items` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='倉庫の材料を使う製作レシピ';

CREATE TABLE `equipment_definitions` (
  `item_id` bigint(20) unsigned NOT NULL COMMENT '装備品の品目ID',
  `slot_code` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '装着可能な部位',
  `set_id` bigint(20) unsigned DEFAULT NULL COMMENT 'セットID。単品装備はNULL',
  `weapon_type_code` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '武器枠の武器種。他部位はNULL',
  PRIMARY KEY (`item_id`),
  UNIQUE KEY `equipment_definitions_item_id_slot_code_unique` (`item_id`,`slot_code`),
  KEY `equipment_definitions_set_id_foreign` (`set_id`),
  KEY `equipment_definitions_weapon_type_code_foreign` (`weapon_type_code`),
  CONSTRAINT `equipment_definitions_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`),
  CONSTRAINT `equipment_definitions_set_id_foreign` FOREIGN KEY (`set_id`) REFERENCES `equipment_sets` (`id`),
  CONSTRAINT `equipment_definitions_weapon_type_code_foreign` FOREIGN KEY (`weapon_type_code`) REFERENCES `weapon_types` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='装備できる品目の部位と所属セット。';

CREATE TABLE `equipment_effects` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `item_id` bigint(20) unsigned NOT NULL COMMENT '対象装備品ID',
  `stat_code` varchar(48) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '対象能力。例：移動速度・運搬重量上限',
  `operation` enum('add','percent','percentage_points') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '固定値加算・相対％・確率ポイント加算',
  `value` decimal(12,4) NOT NULL COMMENT '効果量。percentの5は5％、percentage_pointsの2は2ポイント',
  PRIMARY KEY (`id`),
  KEY `equipment_effects_item_id_foreign` (`item_id`),
  CONSTRAINT `equipment_effects_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `equipment_definitions` (`item_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='装備単体に付く能力効果。';

CREATE TABLE `equipment_instances` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL COMMENT '所有者',
  `item_id` bigint(20) unsigned NOT NULL COMMENT '品目',
  `carrier_id` bigint(20) unsigned DEFAULT NULL COMMENT '荷物として運搬中の妖精',
  `equipment_id` bigint(20) unsigned DEFAULT NULL COMMENT '装着中の部位レコード',
  PRIMARY KEY (`id`),
  UNIQUE KEY `equipment_instances_equipment_id_unique` (`equipment_id`),
  KEY `equipment_instances_item_id_foreign` (`item_id`),
  KEY `equipment_instances_carrier_id_foreign` (`carrier_id`),
  KEY `equipment_placement` (`user_id`,`carrier_id`,`equipment_id`,`item_id`),
  CONSTRAINT `equipment_instances_carrier_id_foreign` FOREIGN KEY (`carrier_id`) REFERENCES `characters` (`id`) ON DELETE CASCADE,
  CONSTRAINT `equipment_instances_equipment_id_foreign` FOREIGN KEY (`equipment_id`) REFERENCES `character_equipment` (`id`) ON DELETE SET NULL,
  CONSTRAINT `equipment_instances_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`),
  CONSTRAINT `equipment_instances_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='装備の現物。携行者と装着枠がともにNULLなら所有者の倉庫にある。';

CREATE TABLE `equipment_set_effects` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `set_id` bigint(20) unsigned NOT NULL COMMENT '対象セットID',
  `required_pieces` tinyint(3) unsigned NOT NULL COMMENT '効果が発動する装着部位数',
  `stat_code` varchar(48) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '対象能力。例：移動速度・運搬重量上限',
  `operation` enum('add','percent','percentage_points') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '固定値加算・相対％・確率ポイント加算',
  `value` decimal(12,4) NOT NULL COMMENT '効果量。percentの5は5％、percentage_pointsの2は2ポイント',
  PRIMARY KEY (`id`),
  KEY `equipment_set_effects_set_id_foreign` (`set_id`),
  CONSTRAINT `equipment_set_effects_set_id_foreign` FOREIGN KEY (`set_id`) REFERENCES `equipment_sets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='セット装備の必要部位数と発動効果。';

CREATE TABLE `equipment_sets` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'セットの固定コード',
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'セットの表示名',
  PRIMARY KEY (`id`),
  UNIQUE KEY `equipment_sets_code_unique` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='セット装備の名称。';

CREATE TABLE `failed_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '失敗ジョブの内部ID。',
  `uuid` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ジョブを識別するUUID。',
  `connection` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ジョブが使用したキュー接続名。',
  `queue` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ジョブが登録されたキュー名。',
  `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ジョブの実行に使うシリアライズ済みデータ。',
  `exception` longtext COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '失敗時の例外情報。',
  `failed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '失敗を記録した日時。',
  PRIMARY KEY (`id`),
  UNIQUE KEY `failed_jobs_uuid_unique` (`uuid`),
  KEY `failed_jobs_connection_queue_failed_at_index` (`connection`,`queue`,`failed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Laravelキューで失敗として記録されたジョブ。';

CREATE TABLE `gps_harvest_states` (
  `user_id` bigint(20) unsigned NOT NULL,
  `request_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '同じ収穫操作の再送を識別するID',
  `harvested_at` datetime(3) NOT NULL COMMENT '前回の現地収穫が成功した時刻',
  `result` json NOT NULL COMMENT '通信途絶・再表示用の直近の収穫結果',
  PRIMARY KEY (`user_id`),
  CONSTRAINT `gps_harvest_states_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='ユーザーごとの直近の現地収穫';

CREATE TABLE `harvest_expedition_members` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `expedition_id` bigint(20) unsigned NOT NULL,
  `character_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `reference` char(36) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '申込の再送を識別する番号',
  `fingerprint` char(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '同じ受付番号で別内容が再送されるのを防ぐ',
  `host` tinyint(1) NOT NULL,
  `cancelled` tinyint(1) NOT NULL DEFAULT '0',
  `local_day` date DEFAULT NULL COMMENT '駐屯地収穫を申し込んだ日本時間の日付',
  `level` int(10) unsigned NOT NULL,
  `specialty` tinyint(3) unsigned NOT NULL,
  `equipment` json NOT NULL COMMENT '発動する装備効果の記録',
  `supplies` json NOT NULL COMMENT '倉庫から取り置いた品と共有効果',
  `rewards` json DEFAULT NULL COMMENT '当選枠・品目・個数。帰着後のみ本人に公開',
  `exp` int(10) unsigned NOT NULL DEFAULT '0',
  `result_read_at` timestamp NULL DEFAULT NULL COMMENT '所有者が帰着後の収穫明細を初めて開いた日時',
  `home_id` bigint(20) unsigned DEFAULT NULL,
  `route` json DEFAULT NULL COMMENT 'この妖精の駐屯地から狩場への往復経路',
  `departed_at` timestamp NULL DEFAULT NULL,
  `arrives_at` timestamp NULL DEFAULT NULL,
  `returns_at` timestamp NULL DEFAULT NULL,
  `settled_at` timestamp NULL DEFAULT NULL,
  `personal_start_bps` smallint(5) unsigned DEFAULT NULL,
  `tree_start_bps` smallint(5) unsigned DEFAULT NULL,
  `stay_seconds` int(10) unsigned DEFAULT NULL,
  `personal_gain_bps` smallint(5) unsigned DEFAULT NULL COMMENT '実際に加算した個人熟練度。100で1ポイント、NULLは未計上',
  `tree_gain_bps` smallint(5) unsigned DEFAULT NULL COMMENT '出発時の所属村への実貢献。上限超過分を除く',
  `unloaded_at_return` tinyint(1) DEFAULT NULL COMMENT '帰着時に倉庫へ荷下ろししたか。帰着前と記録開始前はNULL',
  PRIMARY KEY (`id`),
  UNIQUE KEY `harvest_expedition_members_reference_unique` (`reference`),
  KEY `harvest_expedition_members_expedition_id_foreign` (`expedition_id`),
  KEY `harvest_expedition_members_character_id_local_day_index` (`character_id`,`local_day`),
  KEY `harvest_expedition_members_user_id_id_index` (`user_id`,`id`),
  KEY `harvest_member_unread_index` (`user_id`,`cancelled`,`result_read_at`,`expedition_id`),
  KEY `harvest_contributor` (`home_id`,`user_id`),
  KEY `quest_returns` (`user_id`,`settled_at`),
  CONSTRAINT `harvest_expedition_members_character_id_foreign` FOREIGN KEY (`character_id`) REFERENCES `characters` (`id`) ON DELETE CASCADE,
  CONSTRAINT `harvest_expedition_members_expedition_id_foreign` FOREIGN KEY (`expedition_id`) REFERENCES `harvest_expeditions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `harvest_expedition_members_home_id_foreign` FOREIGN KEY (`home_id`) REFERENCES `villages` (`id`),
  CONSTRAINT `harvest_expedition_members_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `harvest_expeditions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `origin_id` bigint(20) unsigned NOT NULL,
  `target_id` bigint(20) unsigned NOT NULL,
  `mode` varchar(8) COLLATE utf8mb4_unicode_ci NOT NULL,
  `title` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `state` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'waiting, outbound, harvesting, returning, done, cancelled',
  `route` json NOT NULL COMMENT '往路と復路のセル列・地形係数込みの秒数',
  `next_at` timestamp NULL DEFAULT NULL,
  `departed_at` timestamp NULL DEFAULT NULL,
  `harvest_at` timestamp NULL DEFAULT NULL,
  `return_at` timestamp NULL DEFAULT NULL,
  `harvest_seconds` smallint(5) unsigned NOT NULL DEFAULT '0' COMMENT '遠征受付時の収穫地の滞在秒数',
  PRIMARY KEY (`id`),
  KEY `harvest_expeditions_target_id_foreign` (`target_id`),
  KEY `harvest_expeditions_next_at_id_index` (`next_at`,`id`),
  KEY `harvest_expeditions_origin_id_state_index` (`origin_id`,`state`),
  CONSTRAINT `harvest_expeditions_origin_id_foreign` FOREIGN KEY (`origin_id`) REFERENCES `villages` (`id`),
  CONSTRAINT `harvest_expeditions_target_id_foreign` FOREIGN KEY (`target_id`) REFERENCES `villages` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `honors` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `kind` enum('title','medal') COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `criteria` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `honors_code_unique` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `inventory_discards` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL COMMENT '廃棄した所有者',
  `reference` char(36) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '確認した廃棄操作の受付番号',
  `item_id` bigint(20) unsigned NOT NULL COMMENT '廃棄した品目',
  `instance_id` bigint(20) unsigned DEFAULT NULL COMMENT '廃棄済み装備の個体ID。スタック品はNULL',
  `quantity` bigint(20) unsigned NOT NULL COMMENT '廃棄した数量',
  `discarded_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '廃棄を確定した日時',
  PRIMARY KEY (`id`),
  UNIQUE KEY `inventory_discards_user_id_reference_unique` (`user_id`,`reference`),
  KEY `inventory_discards_item_id_foreign` (`item_id`),
  CONSTRAINT `inventory_discards_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`),
  CONSTRAINT `inventory_discards_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='倉庫からの廃棄履歴。受付番号で同じ操作の二重減算を防ぐ';

CREATE TABLE `inventory_grants` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `grant_key` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '配布単位の固定キー',
  `granted_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '配布日時',
  PRIMARY KEY (`id`),
  UNIQUE KEY `inventory_grants_user_id_grant_key_unique` (`user_id`,`grant_key`),
  CONSTRAINT `inventory_grants_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='同一の在庫配布を二重適用しないための記録';

CREATE TABLE `inventory_uses` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `reference` char(36) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '1回の使用操作を識別する再送用ID',
  `item_id` bigint(20) unsigned NOT NULL,
  `effect_code` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '使用時点の効果',
  `value` int(10) unsigned NOT NULL COMMENT '使用時点の効果量',
  `used_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '効果開始日時',
  `expires_at` timestamp NULL DEFAULT NULL COMMENT '期間効果の終了日時。永久はNULL',
  PRIMARY KEY (`id`),
  UNIQUE KEY `inventory_uses_user_id_reference_unique` (`user_id`,`reference`),
  KEY `inventory_uses_item_id_foreign` (`item_id`),
  KEY `inventory_uses_user_id_effect_code_expires_at_index` (`user_id`,`effect_code`,`expires_at`),
  CONSTRAINT `inventory_uses_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`),
  CONSTRAINT `inventory_uses_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='倉庫からの使用履歴。使用時の効果と期限を保存し、期間効果の付与記録を兼ねる。';

CREATE TABLE `item_categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '分類コード',
  `name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '分類の表示名',
  PRIMARY KEY (`id`),
  UNIQUE KEY `item_categories_code_unique` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='倉庫に表示するアイテムの分類。';

CREATE TABLE `items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '地形データの文字列item_idに対応する固定コード',
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '品目の表示名',
  `category_id` bigint(20) unsigned NOT NULL COMMENT '表示分類ID',
  `unit_weight` int(10) unsigned NOT NULL DEFAULT '10' COMMENT '妖精のカバンでの1個の重量。標準10',
  `description` text COLLATE utf8mb4_unicode_ci COMMENT '持ち物画面などに表示する品目説明',
  `rarity` enum('normal','rare','super_rare','epic') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'normal' COMMENT '持ち物画面に表示する品目のグレード',
  `shop_price_coins` int(10) unsigned DEFAULT NULL COMMENT 'ショップの販売単価（コイン）。NULLは価格未設定で販売停止',
  `is_discardable` tinyint(1) NOT NULL DEFAULT '1' COMMENT 'ユーザー倉庫から廃棄できる品目',
  `is_village_collectible` tinyint(1) NOT NULL DEFAULT '0' COMMENT '村独自枠に登録された品目。配置終了後も図鑑の対象になる',
  PRIMARY KEY (`id`),
  UNIQUE KEY `items_code_unique` (`code`),
  KEY `items_category_id_foreign` (`category_id`),
  CONSTRAINT `items_category_id_foreign` FOREIGN KEY (`category_id`) REFERENCES `item_categories` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='収穫・装備・消費・課金に共通する品目マスタ。';

CREATE TABLE `job_batches` (
  `id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ジョブバッチの識別子。',
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ジョブバッチの表示名。',
  `total_jobs` int(11) NOT NULL COMMENT 'バッチに登録したジョブの総数。',
  `pending_jobs` int(11) NOT NULL COMMENT 'バッチの未完了ジョブ数。',
  `failed_jobs` int(11) NOT NULL COMMENT 'バッチ内で失敗したジョブ数。',
  `failed_job_ids` longtext COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '失敗したジョブの識別子一覧。',
  `options` mediumtext COLLATE utf8mb4_unicode_ci COMMENT 'バッチのシリアライズ済み設定。',
  `cancelled_at` int(11) DEFAULT NULL COMMENT 'キャンセル日時。Unix時刻の秒。NULLは未キャンセル。',
  `created_at` int(11) NOT NULL COMMENT 'バッチ作成日時。Unix時刻の秒。',
  `finished_at` int(11) DEFAULT NULL COMMENT 'バッチ完了日時。Unix時刻の秒。NULLは未完了。',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Laravelキューのジョブバッチと進行状況。';

CREATE TABLE `jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT 'キュー内のジョブID。',
  `queue` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ジョブが登録されたキュー名。',
  `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ジョブの実行に使うシリアライズ済みデータ。',
  `attempts` smallint(5) unsigned NOT NULL COMMENT 'ジョブの実行試行回数。',
  `reserved_at` int(10) unsigned DEFAULT NULL COMMENT 'ワーカーが確保した日時。Unix時刻の秒。NULLは未確保。',
  `available_at` int(10) unsigned NOT NULL COMMENT 'ジョブを実行可能になる日時。Unix時刻の秒。',
  `created_at` int(10) unsigned NOT NULL COMMENT 'ジョブの登録日時。Unix時刻の秒。',
  PRIMARY KEY (`id`),
  KEY `jobs_queue_index` (`queue`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='LaravelのDBキューに登録されたジョブ。';

CREATE TABLE `login_bonus_claims` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL COMMENT '受け取ったユーザー',
  `login_date` date NOT NULL COMMENT '日本時間でのログイン日',
  `streak_day` int(10) unsigned NOT NULL COMMENT '受取時点の連続日数',
  `rewards` json NOT NULL COMMENT '実際に付与した品目、表示名、数量の控え',
  `granted_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '倉庫に付与した時刻',
  PRIMARY KEY (`id`),
  UNIQUE KEY `login_bonus_claims_user_id_login_date_unique` (`user_id`,`login_date`),
  CONSTRAINT `login_bonus_claims_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='アカウントごとの連続ログイン報酬の受取記録';

CREATE TABLE `login_bonus_days` (
  `streak_day` int(10) unsigned NOT NULL COMMENT '既存の報酬表と共通の日数キー。0 は既定',
  `select_count` tinyint(3) unsigned NOT NULL COMMENT '選択して確定する種類数（1〜3）',
  PRIMARY KEY (`streak_day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='通算ログインボーナスの日別選択数';

CREATE TABLE `login_bonus_rewards` (
  `streak_day` int(10) unsigned NOT NULL COMMENT '連続日数。0は既定報酬',
  `item_id` bigint(20) unsigned NOT NULL COMMENT '付与する品目',
  `quantity` smallint(5) unsigned NOT NULL COMMENT '1回の付与個数',
  PRIMARY KEY (`streak_day`,`item_id`),
  KEY `login_bonus_rewards_item_id_foreign` (`item_id`),
  CONSTRAINT `login_bonus_rewards_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='連続ログイン日数ごとの倉庫報酬。0は未設定日に使う既定報酬';

CREATE TABLE `login_bonus_visits` (
  `user_id` bigint(20) unsigned NOT NULL COMMENT 'ログインしたユーザー',
  `login_date` date NOT NULL COMMENT '日本時間のログイン日',
  `day` int(10) unsigned NOT NULL COMMENT '当日までの通算ログイン日数',
  PRIMARY KEY (`user_id`,`login_date`),
  UNIQUE KEY `login_bonus_visits_user_id_day_unique` (`user_id`,`day`),
  CONSTRAINT `login_bonus_visits_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='ログイン報酬の対象になった日。受取前も通算に含む';

CREATE TABLE `migrations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT COMMENT 'マイグレーション履歴の内部ID。',
  `migration` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '適用済みのマイグレーション名。拡張子は含まない。',
  `batch` int(11) NOT NULL COMMENT '同じ実行回に適用されたマイグレーションのバッチ番号。',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Laravelが適用したマイグレーションの履歴。';

CREATE TABLE `notifications` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '通知のユニークID',
  `user_id` bigint(20) unsigned NOT NULL COMMENT '通知を受け取るユーザーのID（users.id）。',
  `notification_type` int(11) NOT NULL COMMENT '通知タイプ',
  `related_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '通知の関連先モデルの種別。関連先がなければNULL。',
  `related_id` bigint(20) unsigned DEFAULT NULL COMMENT 'related_typeが示すモデルのレコードID。関連先がなければNULL。',
  `value` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '何かしらのデータ',
  `read_at` timestamp NULL DEFAULT NULL COMMENT '既読日時（nullなら未読）',
  `notified_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '通知日時',
  `created_at` timestamp NULL DEFAULT NULL COMMENT 'レコード作成日時。',
  `updated_at` timestamp NULL DEFAULT NULL COMMENT 'レコード更新日時。',
  `mail_due_at` timestamp NULL DEFAULT NULL COMMENT 'お知らせメール配信予定日時。対象外・処理済みはNULL',
  `return_details` json DEFAULT NULL COMMENT '帰着した遠征参加IDと、満杯のときの帰着時重量・上限',
  PRIMARY KEY (`id`),
  KEY `notifications_related_type_related_id_index` (`related_type`,`related_id`),
  KEY `notifications_user_id_read_at_notified_at_index` (`user_id`,`read_at`,`notified_at`),
  KEY `notifications_notification_type_index` (`notification_type`),
  KEY `notifications_mail_due_at_index` (`mail_due_at`),
  CONSTRAINT `notifications_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='ユーザー宛てのゲーム内通知と既読状態。';

CREATE TABLE `operator_gift_deliveries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `gift_id` bigint(20) unsigned NOT NULL,
  `reference` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `available_at` datetime NOT NULL,
  `expires_at` datetime DEFAULT NULL,
  `last_user_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `operator_gift_deliveries_gift_id_available_at_unique` (`gift_id`,`available_at`),
  UNIQUE KEY `operator_gift_deliveries_reference_unique` (`reference`),
  CONSTRAINT `operator_gift_deliveries_gift_id_foreign` FOREIGN KEY (`gift_id`) REFERENCES `operator_gifts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `operator_gift_items` (
  `gift_id` bigint(20) unsigned NOT NULL,
  `item_id` bigint(20) unsigned NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  PRIMARY KEY (`gift_id`,`item_id`),
  KEY `operator_gift_items_item_id_foreign` (`item_id`),
  CONSTRAINT `operator_gift_items_gift_id_foreign` FOREIGN KEY (`gift_id`) REFERENCES `operator_gifts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `operator_gift_items_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `operator_gift_templates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contents` json NOT NULL COMMENT '宛先と日時を含まない配布内容',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `operator_gift_templates_name_unique` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `operator_gifts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `reference` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `title` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `last_user_id` bigint(20) unsigned NOT NULL COMMENT '全員配布時の対象上限',
  `item_id` bigint(20) unsigned DEFAULT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `message` text COLLATE utf8mb4_unicode_ci,
  `coins` int(10) unsigned NOT NULL DEFAULT '0',
  `mode` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'now',
  `starts_at` datetime DEFAULT NULL,
  `next_at` datetime DEFAULT NULL,
  `last_on` date DEFAULT NULL,
  `claim_minutes` int(10) unsigned DEFAULT NULL,
  `stopped_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `operator_gifts_reference_unique` (`reference`),
  KEY `operator_gifts_user_id_foreign` (`user_id`),
  KEY `operator_gifts_item_id_foreign` (`item_id`),
  KEY `operator_gifts_next_at_index` (`next_at`),
  CONSTRAINT `operator_gifts_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`),
  CONSTRAINT `operator_gifts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `password_reset_tokens` (
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'パスワード再設定を要求したアカウントのメールアドレス。',
  `token` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '再設定トークンのハッシュ。',
  `created_at` timestamp NULL DEFAULT NULL COMMENT '再設定トークンを発行した日時。',
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Laravelのパスワード再設定トークン。';

CREATE TABLE `personal_access_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT 'アクセストークンの内部ID。',
  `tokenable_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'トークン所有者のモデル種別。',
  `tokenable_id` bigint(20) unsigned NOT NULL COMMENT 'tokenable_typeが示す所有者のレコードID。',
  `name` text COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'アクセストークンを識別する表示名。',
  `token` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'アクセストークンのSHA-256ハッシュ。',
  `abilities` text COLLATE utf8mb4_unicode_ci COMMENT 'トークンに付与した操作権限の一覧。',
  `last_used_at` timestamp NULL DEFAULT NULL COMMENT '最後にトークンを使用した日時。',
  `expires_at` timestamp NULL DEFAULT NULL COMMENT '個別トークンに設定した有効期限。NULLなら個別期限なし。',
  `created_at` timestamp NULL DEFAULT NULL COMMENT 'トークンの作成日時。',
  `updated_at` timestamp NULL DEFAULT NULL COMMENT 'トークンの更新日時。',
  PRIMARY KEY (`id`),
  UNIQUE KEY `personal_access_tokens_token_unique` (`token`),
  KEY `personal_access_tokens_tokenable_type_tokenable_id_index` (`tokenable_type`,`tokenable_id`),
  KEY `personal_access_tokens_expires_at_index` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Laravel Sanctumの個人アクセストークンと権限。';

CREATE TABLE `player_reward_claims` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `reward_key` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `item_id` bigint(20) unsigned DEFAULT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `player_reward_claims_user_id_reward_key_unique` (`user_id`,`reward_key`),
  KEY `player_reward_claims_item_id_foreign` (`item_id`),
  CONSTRAINT `player_reward_claims_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`),
  CONSTRAINT `player_reward_claims_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `prefectures` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT COMMENT '都道府県マスタの内部ID。',
  `name` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '都道府県名。',
  `view_name` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '都道府県の表示用名称。',
  `furigana` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '都道府県名の読み。',
  `code` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '都道府県を表すコード。',
  `order_sort` smallint(6) NOT NULL DEFAULT '0' COMMENT '一覧の並び順。小さい値を先に表示する。',
  `created_at` timestamp NULL DEFAULT NULL COMMENT 'レコード作成日時。',
  `updated_at` timestamp NULL DEFAULT NULL COMMENT 'レコード更新日時。',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '論理削除日時。NULLは有効。',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='都道府県マスタ。村の地域分類と管理画面の選択肢に使う。';

CREATE TABLE `sessions` (
  `id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'DBセッションの識別子。',
  `user_id` bigint(20) unsigned DEFAULT NULL COMMENT '認証済みユーザーのID。ゲスト等ではNULL。',
  `ip_address` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'セッションを使用した接続元IPアドレス。',
  `user_agent` text COLLATE utf8mb4_unicode_ci COMMENT 'セッションを使用したクライアントのUser-Agent。',
  `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'エンコード済みのセッションデータ。',
  `last_activity` int(11) NOT NULL COMMENT '最後の活動日時。Unix時刻の秒。',
  PRIMARY KEY (`id`),
  KEY `sessions_user_id_index` (`user_id`),
  KEY `sessions_last_activity_index` (`last_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='LaravelのDBセッション。認証や一時的な画面状態を保持する。';

CREATE TABLE `shop_bundle_items` (
  `bundle_id` bigint(20) unsigned NOT NULL,
  `item_id` bigint(20) unsigned NOT NULL,
  `quantity` int(10) unsigned NOT NULL COMMENT '1セットに含める個数',
  `position` int(10) unsigned NOT NULL COMMENT '内訳の表示順',
  PRIMARY KEY (`bundle_id`,`item_id`),
  KEY `shop_bundle_items_item_id_foreign` (`item_id`),
  CONSTRAINT `shop_bundle_items_bundle_id_foreign` FOREIGN KEY (`bundle_id`) REFERENCES `shop_bundles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `shop_bundle_items_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='セット1個に含まれる品目・個数';

CREATE TABLE `shop_bundles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '変更しない販売コード。画像名と注文履歴に使用',
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'セット名',
  `price` int(10) unsigned NOT NULL COMMENT '1セットのショップコイン価格',
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '商品備考。{savings} は単品合計との差額',
  `starts_on` date DEFAULT NULL COMMENT '販売開始日。当日を含む。NULLは開始日の指定なし',
  `ends_on` date DEFAULT NULL COMMENT '販売終了日。当日を含む。NULLは期限なし',
  `purchase_limit` int(10) unsigned DEFAULT NULL COMMENT '期間内のアカウント別購入上限。NULLは無制限',
  `is_active` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'ショップで販売するか',
  PRIMARY KEY (`id`),
  UNIQUE KEY `shop_bundles_code_unique` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='ショップのセット商品と販売条件。日付は日本時間';

CREATE TABLE `shop_coin_allocations` (
  `order_id` bigint(20) unsigned NOT NULL,
  `lot_id` bigint(20) unsigned NOT NULL,
  `quantity` int(10) unsigned NOT NULL COMMENT '使用・失効注文でこの購入分から差し引いた数',
  PRIMARY KEY (`order_id`,`lot_id`),
  KEY `shop_coin_allocations_lot_id_foreign` (`lot_id`),
  CONSTRAINT `shop_coin_allocations_lot_id_foreign` FOREIGN KEY (`lot_id`) REFERENCES `shop_coin_lots` (`id`),
  CONSTRAINT `shop_coin_allocations_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `shop_orders` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `shop_coin_entries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL COMMENT '対応する注文',
  `user_id` bigint(20) unsigned DEFAULT NULL COMMENT '残高の所有者',
  `delta` bigint(20) NOT NULL COMMENT 'コイン増減。使用時は負',
  `balance_after` bigint(20) unsigned NOT NULL COMMENT 'この取引が確定した直後の残高',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '記帳日時',
  `paid_balance_after` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '購入特典を含む有料コインの取引後残高',
  PRIMARY KEY (`id`),
  UNIQUE KEY `shop_coin_entries_order_id_unique` (`order_id`),
  KEY `shop_coin_entries_user_id_id_index` (`user_id`,`id`),
  CONSTRAINT `shop_coin_entries_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `shop_orders` (`id`),
  CONSTRAINT `shop_coin_entries_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='ショップ専用コインの確定済み増減。1注文に1仕訳。';

CREATE TABLE `shop_coin_lots` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `remaining` int(10) unsigned NOT NULL COMMENT '基本とボーナスを合算した未使用数',
  `expires_at` datetime NOT NULL COMMENT '付与の翌年同時刻。境界を含めて利用不可',
  `closed_at` datetime DEFAULT NULL COMMENT '全量使用または失効の処理時刻',
  PRIMARY KEY (`id`),
  UNIQUE KEY `shop_coin_lots_order_id_unique` (`order_id`),
  KEY `coin_lot_owner` (`user_id`,`closed_at`,`expires_at`,`id`),
  KEY `coin_lot_due` (`closed_at`,`expires_at`,`user_id`),
  CONSTRAINT `shop_coin_lots_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `shop_orders` (`id`),
  CONSTRAINT `shop_coin_lots_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `shop_gacha_prizes` (
  `gacha_id` bigint(20) unsigned NOT NULL COMMENT 'ガチャ枠',
  `item_id` bigint(20) unsigned NOT NULL COMMENT '当選時に1個付与する品目',
  `chance_bp` smallint(5) unsigned NOT NULL COMMENT '当選確率。1は0.01%、合計10000で公開',
  `position` int(10) unsigned NOT NULL COMMENT '抽選内訳の表示順',
  PRIMARY KEY (`gacha_id`,`item_id`),
  KEY `shop_gacha_prizes_item_id_foreign` (`item_id`),
  CONSTRAINT `shop_gacha_prizes_gacha_id_foreign` FOREIGN KEY (`gacha_id`) REFERENCES `shop_gachas` (`id`) ON DELETE CASCADE,
  CONSTRAINT `shop_gacha_prizes_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='有料ガチャの景品と1枠あたりの絶対確率';

CREATE TABLE `shop_gachas` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ショップ表示名',
  `price` int(10) unsigned DEFAULT NULL COMMENT '1回のコイン価格。未設定は下書き',
  `position` int(10) unsigned NOT NULL DEFAULT '0' COMMENT 'ショップ表示順',
  `is_active` tinyint(1) NOT NULL DEFAULT '0' COMMENT '公開するか',
  `starts_on` date DEFAULT NULL COMMENT '販売開始日（日本時間）',
  `ends_on` date DEFAULT NULL COMMENT '販売最終日（日本時間、NULLは期限なし）',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='ショップで公開する有料ガチャの枠と販売条件';

CREATE TABLE `shop_orders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned DEFAULT NULL COMMENT '購入者。物理削除後はNULL',
  `reference` char(36) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '同じ購入の再送・復帰に使う取引番号',
  `kind` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'topup: コイン購入、item: 商品購入',
  `status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'pending, completed, cancelled, failed',
  `provider` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'mock: 模擬決済、wallet: コイン残高払い',
  `provider_reference` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '外部決済の取引識別子',
  `product_code` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '購入時のプランまたは品目コード',
  `product_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '購入時の表示名',
  `quantity` int(10) unsigned NOT NULL COMMENT '購入数',
  `unit_coins` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '商品1個のコイン価格',
  `amount_jpy` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '決済額（円）',
  `base_coins` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '基本付与コイン',
  `bonus_percent` tinyint(3) unsigned NOT NULL DEFAULT '0' COMMENT '購入時のボーナス率（％）',
  `bonus_coins` int(10) unsigned NOT NULL DEFAULT '0' COMMENT 'ボーナス付与コイン',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '注文受付日時',
  `completed_at` timestamp NULL DEFAULT NULL COMMENT '取引確定日時',
  `bundle_details` json DEFAULT NULL COMMENT '購入時のセット構成、数量、備考と確認内容の署名',
  `gacha_details` json DEFAULT NULL COMMENT '抽選当時の確率表、確認内容の署名、当選順の景品ID',
  `stripe_live` tinyint(1) NOT NULL DEFAULT '0',
  `payment_intent` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `shop_orders_user_id_reference_unique` (`user_id`,`reference`),
  UNIQUE KEY `shop_orders_provider_provider_reference_unique` (`provider`,`provider_reference`),
  UNIQUE KEY `shop_orders_payment_intent_unique` (`payment_intent`),
  KEY `shop_orders_user_id_kind_id_index` (`user_id`,`kind`,`id`),
  KEY `shop_orders_bundle_limit` (`user_id`,`kind`,`product_code`,`completed_at`),
  KEY `shop_sales_date` (`provider`,`stripe_live`,`status`,`completed_at`),
  KEY `shop_orders_kind_id_index` (`kind`,`id`),
  KEY `shop_orders_reference_index` (`reference`),
  CONSTRAINT `shop_orders_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='ショップの購入依頼と注文時点の明細。退会後も取引記録を保持する。';

CREATE TABLE `spirit_tree_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `village_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `reference` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '奉納の再送識別子。成長の節目ではNULL',
  `kind` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'offering 奉納、level_up レベル上昇',
  `importance` tinyint(3) unsigned NOT NULL COMMENT '1 個別の記録、2 成長の節目',
  `before_level` smallint(5) unsigned NOT NULL,
  `after_level` smallint(5) unsigned NOT NULL,
  `total_exp` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '本人の功績に記録する奉納EXP',
  `tree_exp` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '上限を適用して精霊樹に加算したEXP',
  `quantity` int(10) unsigned NOT NULL DEFAULT '0',
  `items` json DEFAULT NULL COMMENT '奉納当時の品名・単価・数量などの明細',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `blessings` json DEFAULT NULL COMMENT '奉納の再送時に同じ祝福と累計報酬を返すための明細',
  PRIMARY KEY (`id`),
  UNIQUE KEY `spirit_tree_events_user_id_reference_unique` (`user_id`,`reference`),
  KEY `spirit_tree_events_village_id_id_index` (`village_id`,`id`),
  KEY `spirit_tree_events_village_id_kind_id_index` (`village_id`,`kind`,`id`),
  KEY `tree_member_history` (`village_id`,`user_id`,`kind`,`id`),
  KEY `quest_offerings` (`user_id`,`kind`,`created_at`),
  CONSTRAINT `spirit_tree_events_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `spirit_tree_events_village_id_foreign` FOREIGN KEY (`village_id`) REFERENCES `villages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `spirit_tree_preferences` (
  `starts_on` date NOT NULL COMMENT '5日間の開始日（日本時間）',
  `picks` json NOT NULL COMMENT '重複しない通常枠3品と特別枠1品の品目ID',
  PRIMARY KEY (`starts_on`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `spirit_tree_progress` (
  `village_id` bigint(20) unsigned NOT NULL,
  `level` smallint(5) unsigned NOT NULL,
  `quantities` json NOT NULL COMMENT '種別・グレード単位の村全体の奉納数',
  PRIMARY KEY (`village_id`,`level`),
  CONSTRAINT `spirit_tree_progress_village_id_foreign` FOREIGN KEY (`village_id`) REFERENCES `villages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `spirit_tree_requirements` (
  `level` smallint(5) unsigned NOT NULL COMMENT '条件を満たして到達するレベル',
  `requirements` json NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`level`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `support_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `email` varchar(254) COLLATE utf8mb4_unicode_ci NOT NULL,
  `category` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reference` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `body` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'open',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `support_requests_user_id_foreign` (`user_id`),
  KEY `support_requests_status_id_index` (`status`,`id`),
  KEY `support_requests_reference_index` (`reference`),
  CONSTRAINT `support_requests_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `telescope_entries` (
  `sequence` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '監視記録の連番。',
  `uuid` char(36) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '監視記録のUUID。',
  `batch_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '同じ処理で記録されたエントリーをまとめるUUID。',
  `family_hash` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '関連する監視記録をまとめるハッシュ。',
  `should_display_on_index` tinyint(1) NOT NULL DEFAULT '1' COMMENT 'Telescopeの一覧に表示するかを示すフラグ。',
  `type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '監視記録の種別。',
  `content` longtext COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '種別ごとの監視記録の内容。',
  `created_at` datetime DEFAULT NULL COMMENT '監視記録の作成日時。',
  PRIMARY KEY (`sequence`),
  UNIQUE KEY `telescope_entries_uuid_unique` (`uuid`),
  KEY `telescope_entries_batch_id_index` (`batch_id`),
  KEY `telescope_entries_family_hash_index` (`family_hash`),
  KEY `telescope_entries_created_at_index` (`created_at`),
  KEY `telescope_entries_type_should_display_on_index_index` (`type`,`should_display_on_index`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Laravel Telescopeのリクエスト・ジョブ等の監視記録。';

CREATE TABLE `telescope_entries_tags` (
  `entry_uuid` char(36) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'タグが付く監視記録のUUID（telescope_entries.uuid）。',
  `tag` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '監視記録を検索・分類するタグ。',
  PRIMARY KEY (`entry_uuid`,`tag`),
  KEY `telescope_entries_tags_tag_index` (`tag`),
  CONSTRAINT `telescope_entries_tags_entry_uuid_foreign` FOREIGN KEY (`entry_uuid`) REFERENCES `telescope_entries` (`uuid`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Telescopeの監視記録に付いたタグ。';

CREATE TABLE `telescope_monitoring` (
  `tag` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Telescopeで監視対象として指定したタグ。',
  PRIMARY KEY (`tag`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Telescopeが監視対象として登録したタグ。';

CREATE TABLE `terrain_harvest_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `terrain_code` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '収穫する地形のコード',
  `specialty` tinyint(3) unsigned DEFAULT NULL COMMENT '収穫系統。1＝狩猟、2＝採集、NULL＝共通',
  `rarity` enum('normal','rare','super_rare','epic') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '全地形共通の抽選で選ばれるレアリティ',
  `item_id` bigint(20) unsigned NOT NULL COMMENT '収穫する品目ID',
  `specialty_key` tinyint(3) unsigned GENERATED ALWAYS AS (coalesce(`specialty`,0)) VIRTUAL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `terrain_harvest_slot_unique` (`terrain_code`,`specialty`,`rarity`),
  UNIQUE KEY `terrain_harvest_slot_scope_unique` (`terrain_code`,`specialty_key`,`rarity`),
  KEY `terrain_harvest_items_item_id_foreign` (`item_id`),
  CONSTRAINT `terrain_harvest_items_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`),
  CONSTRAINT `terrain_harvest_items_terrain_code_foreign` FOREIGN KEY (`terrain_code`) REFERENCES `terrains` (`code`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='地形別の収穫品。1系統・1レアリティにつき1品。';

CREATE TABLE `terrains` (
  `code` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '地形種別のキー。villages.terrain_codeが参照する。',
  `name` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '地形の表示名。名前が未設定の村にも表示する。',
  `movement_cost` decimal(4,2) NOT NULL DEFAULT '1.00' COMMENT '地形の基本移動コスト係数。',
  `can_pass` tinyint(1) NOT NULL DEFAULT '1' COMMENT '村単位の指定がない場合の通過可否。1で通過可、0で不可。',
  `is_developable` tinyint(1) DEFAULT NULL COMMENT '村単位の指定がない場合の入村可否。1で入村可、0またはNULLで不可。',
  `color` varchar(7) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '#3b82f6' COMMENT '地図のセルに使う地形色。#RRGGBB形式。',
  `sort_order` int(11) NOT NULL DEFAULT '0' COMMENT '地形一覧の並び順。小さい値を先に表示する。',
  `created_at` timestamp NULL DEFAULT NULL COMMENT 'レコード作成日時。',
  `updated_at` timestamp NULL DEFAULT NULL COMMENT 'レコード更新日時。',
  `harvest_seconds` smallint(5) unsigned DEFAULT NULL COMMENT '収穫滞在秒数。NULLは地形フラグの初期値、0は即時帰路',
  `is_territory_eligible` tinyint(1) NOT NULL DEFAULT '1' COMMENT '村の周囲6マスへの編入可否',
  PRIMARY KEY (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='地形種別マスタ。描画色や移動・入村の既定値を保持する。';

CREATE TABLE `treasure_cells` (
  `chest_id` bigint(20) unsigned NOT NULL,
  `village_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`chest_id`,`village_id`),
  KEY `treasure_cells_village_id_foreign` (`village_id`),
  CONSTRAINT `treasure_cells_chest_id_foreign` FOREIGN KEY (`chest_id`) REFERENCES `treasure_chests` (`id`) ON DELETE CASCADE,
  CONSTRAINT `treasure_cells_village_id_foreign` FOREIGN KEY (`village_id`) REFERENCES `villages` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `treasure_chests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `item_id` bigint(20) unsigned NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `village_id` bigint(20) unsigned NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `generation` bigint(20) unsigned NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `treasure_chests_name_unique` (`name`),
  KEY `treasure_chests_item_id_foreign` (`item_id`),
  KEY `treasure_chests_village_id_enabled_id_index` (`village_id`,`enabled`,`id`),
  CONSTRAINT `treasure_chests_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`),
  CONSTRAINT `treasure_chests_village_id_foreign` FOREIGN KEY (`village_id`) REFERENCES `villages` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `treasure_finds` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `chest_id` bigint(20) unsigned NOT NULL,
  `generation` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `village_id` bigint(20) unsigned NOT NULL,
  `item_id` bigint(20) unsigned NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `source` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `treasure_finds_chest_id_generation_unique` (`chest_id`,`generation`),
  KEY `treasure_finds_user_id_foreign` (`user_id`),
  KEY `treasure_finds_village_id_foreign` (`village_id`),
  KEY `treasure_finds_item_id_foreign` (`item_id`),
  CONSTRAINT `treasure_finds_chest_id_foreign` FOREIGN KEY (`chest_id`) REFERENCES `treasure_chests` (`id`),
  CONSTRAINT `treasure_finds_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`),
  CONSTRAINT `treasure_finds_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `treasure_finds_village_id_foreign` FOREIGN KEY (`village_id`) REFERENCES `villages` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `user_blessings` (
  `user_id` bigint(20) unsigned NOT NULL,
  `item_id` bigint(20) unsigned NOT NULL,
  `total` bigint(20) unsigned NOT NULL COMMENT '奉納で授かった数。倉庫から減らしても維持',
  `awarded` json NOT NULL COMMENT '付与済みの段階ごとに品目・数量・奉納受付番号を保持',
  PRIMARY KEY (`user_id`,`item_id`),
  KEY `user_blessings_item_id_foreign` (`item_id`),
  CONSTRAINT `user_blessings_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`),
  CONSTRAINT `user_blessings_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `user_follows` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `follower_id` bigint(20) unsigned NOT NULL COMMENT 'フォローしたユーザー',
  `followed_id` bigint(20) unsigned NOT NULL COMMENT 'フォローされたユーザー',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '解除日時。再フォロー時にNULLへ戻す。',
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_follows_follower_id_followed_id_unique` (`follower_id`,`followed_id`),
  KEY `user_follows_followed_id_deleted_at_follower_id_index` (`followed_id`,`deleted_at`,`follower_id`),
  KEY `user_follows_follower_id_deleted_at_followed_id_index` (`follower_id`,`deleted_at`,`followed_id`),
  CONSTRAINT `user_follows_followed_id_foreign` FOREIGN KEY (`followed_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `user_follows_follower_id_foreign` FOREIGN KEY (`follower_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='ユーザー間の片方向フォロー。解除後も初回通知の履歴を保持する。';

CREATE TABLE `user_harvest_collection` (
  `user_id` bigint(20) unsigned NOT NULL COMMENT '妖精の所有者',
  `item_id` bigint(20) unsigned NOT NULL COMMENT '収穫した品目',
  `harvested_quantity` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '全妖精が収穫で持ち帰った累計個数。購入等のみなら0',
  PRIMARY KEY (`user_id`,`item_id`),
  KEY `user_harvest_collection_item_id_foreign` (`item_id`),
  CONSTRAINT `user_harvest_collection_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`),
  CONSTRAINT `user_harvest_collection_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='図鑑の品目別入手実績。各ユーザー・品目に1行。所在地を保持しない';

CREATE TABLE `user_honors` (
  `user_id` bigint(20) unsigned NOT NULL,
  `honor_id` bigint(20) unsigned NOT NULL,
  `earned_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`,`honor_id`),
  KEY `user_honors_honor_id_foreign` (`honor_id`),
  CONSTRAINT `user_honors_honor_id_foreign` FOREIGN KEY (`honor_id`) REFERENCES `honors` (`id`),
  CONSTRAINT `user_honors_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `user_hunting_masteries` (
  `user_id` bigint(20) unsigned NOT NULL,
  `target_id` bigint(20) unsigned NOT NULL,
  `harvest_count` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT 'この狩場で収穫した参加妖精の延べ数',
  `mastery_bps` smallint(5) unsigned NOT NULL DEFAULT '0' COMMENT '狩場熟練度。10000で100%',
  `gps_harvest_count` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '収穫回数のうちGPSで収穫した回数。本人以外の探索地図では除外',
  PRIMARY KEY (`user_id`,`target_id`),
  KEY `user_hunting_masteries_target_id_foreign` (`target_id`),
  CONSTRAINT `user_hunting_masteries_target_id_foreign` FOREIGN KEY (`target_id`) REFERENCES `villages` (`id`) ON DELETE CASCADE,
  CONSTRAINT `user_hunting_masteries_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `user_inventory_expansions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL COMMENT '増枠対象ユーザーID',
  `added_quantity` int(10) unsigned NOT NULL COMMENT '追加する容量（個数）',
  `source_type` enum('purchase','item') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '購入または拡張アイテム使用',
  `grant_key` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '同じ付与イベントの二重計上を防ぐ識別子',
  `granted_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '増枠の確定日時',
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_inventory_expansions_grant_key_unique` (`grant_key`),
  KEY `user_inventory_expansions_user_id_foreign` (`user_id`),
  CONSTRAINT `user_inventory_expansions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='ユーザー倉庫の増枠履歴。初期200個に増枠分を加算。';

CREATE TABLE `user_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL COMMENT '所有ユーザーID',
  `item_id` bigint(20) unsigned NOT NULL COMMENT '保管する品目ID',
  `quantity` bigint(20) unsigned NOT NULL COMMENT '所持個数。残数0で行を削除',
  `reserved_quantity` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '出発待ちの遠征で確保した数量',
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_items_user_id_item_id_unique` (`user_id`,`item_id`),
  KEY `user_items_item_id_foreign` (`item_id`),
  CONSTRAINT `user_items_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`),
  CONSTRAINT `user_items_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='ユーザー倉庫の品目別所持数。装備中の品を除く。';

CREATE TABLE `user_mutes` (
  `user_id` bigint(20) unsigned NOT NULL,
  `muted_user_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`,`muted_user_id`),
  KEY `user_mutes_muted_user_id_user_id_index` (`muted_user_id`,`user_id`),
  CONSTRAINT `user_mutes_muted_user_id_foreign` FOREIGN KEY (`muted_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `user_mutes_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `user_reports` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `reporter_id` bigint(20) unsigned DEFAULT NULL,
  `reported_user_id` bigint(20) unsigned DEFAULT NULL,
  `reason` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `details` text COLLATE utf8mb4_unicode_ci,
  `source` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'profile=ユーザー、chat=通常発言、boss=討伐発言',
  `message_id` bigint(20) unsigned DEFAULT NULL,
  `evidence` json DEFAULT NULL COMMENT '閲覧権限を検証した発言の控え',
  `status` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `admin_note` text COLLATE utf8mb4_unicode_ci,
  `reviewed_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_reports_reporter_id_source_message_id_unique` (`reporter_id`,`source`,`message_id`),
  KEY `user_reports_status_id_index` (`status`,`id`),
  KEY `user_reports_reported_user_id_id_index` (`reported_user_id`,`id`),
  CONSTRAINT `user_reports_reported_user_id_foreign` FOREIGN KEY (`reported_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `user_reports_reporter_id_foreign` FOREIGN KEY (`reporter_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `user_social_accounts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT 'SNS連携レコードの内部ID。',
  `user_id` bigint(20) unsigned NOT NULL COMMENT '連携先のHiveeユーザーID（users.id）。',
  `provider` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ソーシャルログインプロバイダ名',
  `provider_id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'プロバイダ側のユーザーID',
  `created_at` timestamp NULL DEFAULT NULL COMMENT 'SNS連携を登録した日時。',
  `updated_at` timestamp NULL DEFAULT NULL COMMENT 'SNS連携を更新した日時。',
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_social_accounts_provider_provider_id_unique` (`provider`,`provider_id`),
  KEY `user_social_accounts_user_id_foreign` (`user_id`),
  CONSTRAINT `user_social_accounts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Hiveeのユーザーと外部SNSのログイン識別子の対応。';

CREATE TABLE `users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT 'ユーザーの内部ID。各テーブルの所有者や送受信者の参照に使う。',
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ゲーム内の表示名。新規SNS登録で未設定の間は空文字。',
  `text_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '公開ID（文字列）',
  `village_id` bigint(20) unsigned DEFAULT NULL COMMENT 'ユーザーの所属村ID（villages.id）。妖精の滞在村とは別',
  `village_joined_at` timestamp NULL DEFAULT NULL COMMENT '現在の所属村への入村日時。初回入村と移籍時に更新',
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'アカウントのメールアドレス。SNSから取得できない場合は空文字。',
  `avatar` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'アバター画像のパス',
  `x_id` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'X(旧Twitter)のID',
  `instagram_id` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'InstagramのID',
  `email_verified_at` timestamp NULL DEFAULT NULL COMMENT 'メールアドレスの確認日時。NULLは未確認。',
  `password` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '認証用パスワードのハッシュ。',
  `api_token` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'API用トークン',
  `remember_token` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Laravelのログイン状態保持用トークン。',
  `created_at` timestamp NULL DEFAULT NULL COMMENT 'アカウント作成日時。',
  `updated_at` timestamp NULL DEFAULT NULL COMMENT 'アカウント更新日時。',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT '削除日時',
  `village_transfer_available_at` timestamp NULL DEFAULT NULL COMMENT '次回の村移籍が可能な日時。初回入村・制限解除後はNULL',
  `village_transfer_token` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '直近の村移籍操作番号。再送と古い確認画面を判別',
  `village_naming_pending` tinyint(1) NOT NULL DEFAULT '0' COMMENT '現在の所属村で初入村時の命名を選択中',
  `notification_preferences` json DEFAULT NULL COMMENT '端末共通のプッシュ通知とメールの配信設定',
  `active_email` varchar(255) COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS ((case when isnull(`deleted_at`) then nullif(lower(trim(`email`)),'') end)) VIRTUAL,
  `email_login_enabled_at` timestamp NULL DEFAULT NULL,
  `name_changed_at` timestamp NULL DEFAULT NULL,
  `text_id_changed_at` timestamp NULL DEFAULT NULL,
  `bio` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '村民手帳で公開する自己紹介',
  `is_test_user` tinyint(1) NOT NULL DEFAULT '0' COMMENT '管理画面で作成したテストユーザー',
  `audio_preferences` json DEFAULT NULL COMMENT 'アカウント共通のBGM・効果音設定。未選択はNULL',
  `village_journey` json DEFAULT NULL COMMENT '直近の移籍の経路と出発・到着時刻。所属変更は出発時',
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_text_id_unique` (`text_id`),
  UNIQUE KEY `users_api_token_unique` (`api_token`),
  UNIQUE KEY `users_active_email_unique` (`active_email`),
  KEY `users_village_id_foreign` (`village_id`),
  KEY `users_is_test_user_deleted_at_id_index` (`is_test_user`,`deleted_at`,`id`),
  CONSTRAINT `users_village_id_foreign` FOREIGN KEY (`village_id`) REFERENCES `villages` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Hiveeのユーザーアカウント。表示名・公開ID・所属村を管理する。';

CREATE TABLE `village_gps_drop_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '現地採集の配置ID',
  `village_id` bigint(20) unsigned NOT NULL COMMENT 'GPS用の特別抽選を設定した村ID',
  `rarity` enum('normal','rare') NOT NULL COMMENT '現地採集の特別抽選枠',
  `item_id` bigint(20) unsigned NOT NULL COMMENT '当選時に渡す品目ID',
  `initial_quantity` int(10) unsigned NOT NULL COMMENT 'GPS用に配置した総個数',
  `remaining_quantity` int(10) unsigned NOT NULL COMMENT '全プレイヤーの現地採集で共有する残数。妖精用とは別在庫',
  `weight` int(10) unsigned NOT NULL DEFAULT '1' COMMENT '在庫のある同じ抽選枠内の相対的な重み',
  PRIMARY KEY (`id`),
  UNIQUE KEY `village_id` (`village_id`,`rarity`,`item_id`),
  KEY `item_id` (`item_id`),
  CONSTRAINT `village_gps_drop_items_ibfk_1` FOREIGN KEY (`village_id`) REFERENCES `village_gps_drop_tables` (`village_id`) ON DELETE CASCADE,
  CONSTRAINT `village_gps_drop_items_ibfk_2` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COMMENT='村ごとのGPS専用の限定品と在庫';

CREATE TABLE `village_gps_drop_tables` (
  `village_id` bigint(20) unsigned NOT NULL COMMENT 'GPSで現地採集する村ID',
  `normal_rate_bps` smallint(5) unsigned NOT NULL COMMENT '現地採集1回あたりの特別ノーマル当選率。100で1%',
  `rare_rate_bps` smallint(5) unsigned NOT NULL COMMENT '現地採集1回あたりの特別レア当選率。100で1%',
  PRIMARY KEY (`village_id`),
  CONSTRAINT `village_gps_drop_tables_ibfk_1` FOREIGN KEY (`village_id`) REFERENCES `villages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COMMENT='村ごとのGPS専用追加抽選。残りの確率ははずれ';

CREATE TABLE `village_hunting_masteries` (
  `home_id` bigint(20) unsigned NOT NULL,
  `target_id` bigint(20) unsigned NOT NULL,
  `harvest_count` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT 'この狩場で収穫した参加妖精の延べ数',
  `mastery_bps` smallint(5) unsigned NOT NULL DEFAULT '0' COMMENT '狩場熟練度。10000で100%',
  PRIMARY KEY (`home_id`,`target_id`),
  KEY `village_hunting_masteries_target_id_foreign` (`target_id`),
  CONSTRAINT `village_hunting_masteries_home_id_foreign` FOREIGN KEY (`home_id`) REFERENCES `villages` (`id`) ON DELETE CASCADE,
  CONSTRAINT `village_hunting_masteries_target_id_foreign` FOREIGN KEY (`target_id`) REFERENCES `villages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `village_mastery_contributions` (
  `home_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `contribution_bps` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT 'この村の全狩場への実貢献の累計',
  PRIMARY KEY (`home_id`,`user_id`),
  KEY `village_mastery_contributions_user_id_foreign` (`user_id`),
  CONSTRAINT `village_mastery_contributions_home_id_foreign` FOREIGN KEY (`home_id`) REFERENCES `villages` (`id`) ON DELETE CASCADE,
  CONSTRAINT `village_mastery_contributions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `village_neighbors` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '隣接関係レコードの内部ID。',
  `hex_id` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '隣接判定の起点となるセルのH3 ID（villages.hex_id）。',
  `neighbor_hex_id` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '起点に隣接するセルのH3 ID（villages.hex_id）。',
  PRIMARY KEY (`id`),
  UNIQUE KEY `village_neighbors_hex_id_neighbor_hex_id_unique` (`hex_id`,`neighbor_hex_id`),
  KEY `village_neighbors_hex_id_index` (`hex_id`),
  KEY `village_neighbors_neighbor_hex_id_index` (`neighbor_hex_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='登録済みH3セル間の有向隣接ペア。';

CREATE TABLE `village_special_drop_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '限定品の配置ID',
  `village_id` bigint(20) unsigned NOT NULL COMMENT '特別抽選を設定した村ID',
  `rarity` enum('normal','rare') NOT NULL COMMENT '村内の特別抽選枠',
  `item_id` bigint(20) unsigned NOT NULL COMMENT '当選時に渡す品目ID。全カテゴリが対象',
  `initial_quantity` int(10) unsigned NOT NULL COMMENT '村に配置した総個数',
  `remaining_quantity` int(10) unsigned NOT NULL COMMENT '全プレイヤー共有の残り個数。0は品切れ',
  `weight` int(10) unsigned NOT NULL DEFAULT '1' COMMENT '在庫のある同一枠の候補間で使う相対的な重み',
  PRIMARY KEY (`id`),
  UNIQUE KEY `village_id` (`village_id`,`rarity`,`item_id`),
  KEY `item_id` (`item_id`),
  CONSTRAINT `village_special_drop_items_ibfk_1` FOREIGN KEY (`village_id`) REFERENCES `village_special_drop_tables` (`village_id`) ON DELETE CASCADE,
  CONSTRAINT `village_special_drop_items_ibfk_2` FOREIGN KEY (`item_id`) REFERENCES `items` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COMMENT='村の特別ドロップ候補と数量限定在庫';

CREATE TABLE `village_special_drop_tables` (
  `village_id` bigint(20) unsigned NOT NULL COMMENT '特別抽選を行う収穫先の村ID',
  `normal_rate_bps` smallint(5) unsigned NOT NULL COMMENT '収穫1回あたりの特別ノーマル当選率。100で1%',
  `rare_rate_bps` smallint(5) unsigned NOT NULL COMMENT '収穫1回あたりの特別レア当選率。100で1%',
  PRIMARY KEY (`village_id`),
  CONSTRAINT `village_special_drop_tables_ibfk_1` FOREIGN KEY (`village_id`) REFERENCES `villages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COMMENT='村ごとの追加ドロップ抽選設定。合計当選率の残りははずれ';

CREATE TABLE `villages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT COMMENT '村の内部ID。ユーザーの所属村と妖精の滞在村が参照する。',
  `hex_id` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'セルを一意に識別するH3 ID。地図では解像度8を使用する。',
  `name` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '村の表示名。NULLなら地形名を表示する。',
  `terrain_code` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'plain' COMMENT '村の地形種別（terrains.code）。',
  `level` int(10) unsigned NOT NULL DEFAULT '1' COMMENT '精霊樹の現在レベル。地図上の成長段階の判定に使う。',
  `exp` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '精霊樹の累計経験値。レベル判定とゲージの計算に使う。',
  `can_pass` tinyint(1) DEFAULT NULL COMMENT 'セル単位の通過可否。NULLならterrains.can_passに従う。',
  `is_developable` tinyint(1) DEFAULT NULL COMMENT 'セル単位の入村可否。NULLならterrains.is_developableに従う。実効値が真なら精霊樹を表示する。',
  `latitude` decimal(10,7) NOT NULL COMMENT 'H3セル中心の緯度。十進度。',
  `longitude` decimal(10,7) NOT NULL COMMENT 'H3セル中心の経度。十進度。',
  `prefecture_id` smallint(5) unsigned DEFAULT NULL COMMENT 'セルの地域分類に使う都道府県ID（prefectures.id）。',
  `created_at` timestamp NULL DEFAULT NULL COMMENT '村の登録日時。',
  `updated_at` timestamp NULL DEFAULT NULL COMMENT '村の更新日時。',
  `has_had_residents` tinyint(1) NOT NULL DEFAULT '0' COMMENT '過去に住民が所属した村。無人になっても保持',
  `name_changed_at` timestamp NULL DEFAULT NULL COMMENT '最後の命名・改名日時。村全体の30日待機の起点',
  `flag_filename` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '村旗のサムネイル画像',
  `is_territory_eligible` tinyint(1) DEFAULT NULL COMMENT '周囲への編入可否。NULLは地形を継承',
  `center_village_id` bigint(20) unsigned DEFAULT NULL COMMENT '未所属はNULL、村の中心は自分自身のID',
  `mayor_user_id` bigint(20) unsigned DEFAULT NULL COMMENT '現在の村長。中心以外と無人の村はNULL',
  `founded_at` timestamp NULL DEFAULT NULL COMMENT '7マスで開村した日時。旧村は不明',
  `disbands_at` datetime DEFAULT NULL COMMENT '人口0から7日後の廃村予定日時。再入村で解除',
  PRIMARY KEY (`id`),
  UNIQUE KEY `villages_hex_id_unique` (`hex_id`),
  KEY `villages_terrain_code_foreign` (`terrain_code`),
  KEY `villages_hex_id_index` (`hex_id`),
  KEY `villages_prefecture_id_foreign` (`prefecture_id`),
  KEY `villages_latitude_longitude_index` (`latitude`,`longitude`),
  KEY `villages_mayor_user_id_foreign` (`mayor_user_id`),
  KEY `village_territory_terrain` (`center_village_id`,`terrain_code`),
  KEY `villages_disbands_at_index` (`disbands_at`),
  CONSTRAINT `villages_center_village_id_foreign` FOREIGN KEY (`center_village_id`) REFERENCES `villages` (`id`),
  CONSTRAINT `villages_mayor_user_id_foreign` FOREIGN KEY (`mayor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `villages_prefecture_id_foreign` FOREIGN KEY (`prefecture_id`) REFERENCES `prefectures` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `villages_terrain_code_foreign` FOREIGN KEY (`terrain_code`) REFERENCES `terrains` (`code`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='地図上の登録済みH3セル。地形・入村可否・精霊樹の成長を管理する。';

CREATE TABLE `weapon_type_effects` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `weapon_type_code` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '効果を共有する武器種',
  `stat_code` varchar(48) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '効果の対象能力',
  `operation` enum('add','percent','percentage_points') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '装備基本効果と共通の演算',
  `value` decimal(12,4) NOT NULL COMMENT '効果量。percentの5は5%',
  PRIMARY KEY (`id`),
  UNIQUE KEY `weapon_type_effects_weapon_type_code_stat_code_operation_unique` (`weapon_type_code`,`stat_code`,`operation`),
  CONSTRAINT `weapon_type_effects_weapon_type_code_foreign` FOREIGN KEY (`weapon_type_code`) REFERENCES `weapon_types` (`code`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='武器種の得意系統だけに加算する効果';

CREATE TABLE `weapon_types` (
  `code` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '武器種コード',
  `name` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '武器種の表示名',
  `bonus_specialty` tinyint(3) unsigned NOT NULL COMMENT '追加効果の系統。1=狩猟、2=採集。装備制限ではない',
  PRIMARY KEY (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='武器種と追加効果を得意とする妖精の系統';

SET FOREIGN_KEY_CHECKS = @OLD_FOREIGN_KEY_CHECKS;
