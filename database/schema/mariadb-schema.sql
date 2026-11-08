/*M!999999\- enable the sandbox mode */ 

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;
DROP TABLE IF EXISTS `access_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `access_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `role_code` varchar(16) DEFAULT NULL,
  `type` varchar(16) NOT NULL,
  `occurred_at` timestamp NOT NULL,
  `note` varchar(500) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `access_events_actor_id_foreign` (`actor_id`),
  KEY `access_events_user_id_occurred_at_index` (`user_id`,`occurred_at`),
  KEY `access_events_role_code_occurred_at_index` (`role_code`,`occurred_at`),
  CONSTRAINT `access_events_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `access_events_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `account_claim_attempts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `account_claim_attempts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `customer_account_id` bigint(20) unsigned NOT NULL,
  `phone_key` varchar(9) NOT NULL,
  `outcome` varchar(16) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `account_claim_attempts_customer_account_id_phone_key_index` (`customer_account_id`,`phone_key`),
  KEY `account_claim_attempts_phone_key_index` (`phone_key`),
  CONSTRAINT `account_claim_attempts_customer_account_id_foreign` FOREIGN KEY (`customer_account_id`) REFERENCES `customer_accounts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `account_claim_reopenings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `account_claim_reopenings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `customer_account_id` bigint(20) unsigned NOT NULL,
  `phone_key` varchar(9) NOT NULL,
  `kind` varchar(16) NOT NULL,
  `after_attempt_id` bigint(20) unsigned DEFAULT NULL,
  `account_claim_id` bigint(20) unsigned DEFAULT NULL,
  `was_revoked_at` timestamp NULL DEFAULT NULL,
  `was_revoked_by_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `account_claim_reopenings_account_claim_id_foreign` (`account_claim_id`),
  KEY `account_claim_reopenings_was_revoked_by_id_foreign` (`was_revoked_by_id`),
  KEY `account_claim_reopenings_user_id_foreign` (`user_id`),
  KEY `account_claim_reopenings_customer_account_id_phone_key_index` (`customer_account_id`,`phone_key`),
  CONSTRAINT `account_claim_reopenings_account_claim_id_foreign` FOREIGN KEY (`account_claim_id`) REFERENCES `account_claims` (`id`),
  CONSTRAINT `account_claim_reopenings_customer_account_id_foreign` FOREIGN KEY (`customer_account_id`) REFERENCES `customer_accounts` (`id`),
  CONSTRAINT `account_claim_reopenings_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `account_claim_reopenings_was_revoked_by_id_foreign` FOREIGN KEY (`was_revoked_by_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `account_claims`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `account_claims` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `customer_account_id` bigint(20) unsigned NOT NULL,
  `phone_key` varchar(9) NOT NULL,
  `class` varchar(24) DEFAULT NULL,
  `disposition` varchar(16) NOT NULL,
  `outcome` varchar(16) NOT NULL,
  `name_given` varchar(255) DEFAULT NULL,
  `rows_given` int(10) unsigned NOT NULL DEFAULT 0,
  `rows_withheld` int(10) unsigned NOT NULL DEFAULT 0,
  `orders_given` int(10) unsigned NOT NULL DEFAULT 0,
  `orders_withheld` int(10) unsigned NOT NULL DEFAULT 0,
  `revoked_at` timestamp NULL DEFAULT NULL,
  `revoked_by_id` bigint(20) unsigned DEFAULT NULL,
  `revoked_clients` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`revoked_clients`)),
  `resolution` varchar(16) DEFAULT NULL,
  `resolution_reason` text DEFAULT NULL,
  `resolved_clients` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`resolved_clients`)),
  `resolved_at` timestamp NULL DEFAULT NULL,
  `resolved_by_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `account_claims_customer_account_id_phone_key_unique` (`customer_account_id`,`phone_key`),
  KEY `account_claims_revoked_by_id_foreign` (`revoked_by_id`),
  KEY `account_claims_phone_key_index` (`phone_key`),
  KEY `account_claims_resolved_by_id_foreign` (`resolved_by_id`),
  CONSTRAINT `account_claims_customer_account_id_foreign` FOREIGN KEY (`customer_account_id`) REFERENCES `customer_accounts` (`id`),
  CONSTRAINT `account_claims_resolved_by_id_foreign` FOREIGN KEY (`resolved_by_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `account_claims_revoked_by_id_foreign` FOREIGN KEY (`revoked_by_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `blog_comments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `blog_comments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `blog_post_id` bigint(20) unsigned NOT NULL,
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'approved',
  `body` text NOT NULL,
  `posted_at` datetime NOT NULL,
  `legacy_author_id` int(10) unsigned NOT NULL DEFAULT 0,
  `author_name` varchar(255) DEFAULT NULL,
  `author_email` varchar(255) DEFAULT NULL,
  `author_site` varchar(255) DEFAULT NULL,
  `auth_provider` varchar(100) DEFAULT NULL,
  `ip` int(11) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `blog_comments_legacy_id_unique` (`legacy_id`),
  KEY `blog_comments_parent_id_foreign` (`parent_id`),
  KEY `blog_comments_post_status_index` (`blog_post_id`,`status`),
  CONSTRAINT `blog_comments_blog_post_id_foreign` FOREIGN KEY (`blog_post_id`) REFERENCES `blog_posts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `blog_comments_parent_id_foreign` FOREIGN KEY (`parent_id`) REFERENCES `blog_comments` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `blog_post_params`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `blog_post_params` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `blog_post_id` bigint(20) unsigned NOT NULL,
  `name` varchar(255) NOT NULL,
  `value` text NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `blog_post_params_post_name_unique` (`blog_post_id`,`name`),
  CONSTRAINT `blog_post_params_blog_post_id_foreign` FOREIGN KEY (`blog_post_id`) REFERENCES `blog_posts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `blog_posts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `blog_posts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `blog_id` bigint(20) unsigned NOT NULL,
  `slug` varchar(255) NOT NULL,
  `title` varchar(255) NOT NULL,
  `featured_image` varchar(255) DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'draft',
  `published_at` datetime DEFAULT NULL,
  `body` mediumtext NOT NULL,
  `body_before_cut` text DEFAULT NULL,
  `cut_link_label` varchar(255) DEFAULT NULL,
  `comments_allowed` tinyint(1) NOT NULL DEFAULT 1,
  `meta_title` varchar(255) DEFAULT NULL,
  `meta_keywords` text DEFAULT NULL,
  `meta_description` text DEFAULT NULL,
  `legacy_author_id` int(10) unsigned NOT NULL DEFAULT 0,
  `ours_since` timestamp NULL DEFAULT NULL,
  `author_name` varchar(150) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `blog_posts_blog_id_slug_unique` (`blog_id`,`slug`),
  UNIQUE KEY `blog_posts_legacy_id_unique` (`legacy_id`),
  KEY `blog_posts_feed_index` (`blog_id`,`status`,`published_at`),
  CONSTRAINT `blog_posts_blog_id_foreign` FOREIGN KEY (`blog_id`) REFERENCES `blogs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `blogs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `blogs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `locale` varchar(5) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `name` varchar(255) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'public',
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `blogs_slug_unique` (`slug`),
  UNIQUE KEY `blogs_legacy_id_unique` (`legacy_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `board_group_categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `board_group_categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `board_group_id` bigint(20) unsigned NOT NULL,
  `catalogue_category_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `board_group_categories_catalogue_category_id_unique` (`catalogue_category_id`),
  KEY `board_group_categories_board_group_id_foreign` (`board_group_id`),
  CONSTRAINT `board_group_categories_board_group_id_foreign` FOREIGN KEY (`board_group_id`) REFERENCES `board_groups` (`id`) ON DELETE CASCADE,
  CONSTRAINT `board_group_categories_catalogue_category_id_foreign` FOREIGN KEY (`catalogue_category_id`) REFERENCES `catalogue_categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `board_groups`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `board_groups` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(64) NOT NULL,
  `sort` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `board_marks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `board_marks` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(16) NOT NULL,
  `mark` varchar(3) NOT NULL,
  `name_uk` varchar(255) NOT NULL,
  `name_ru` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `board_marks_code_unique` (`code`),
  UNIQUE KEY `board_marks_mark_unique` (`mark`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `cache`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `cache` (
  `key` varchar(255) NOT NULL,
  `value` mediumtext NOT NULL,
  `expiration` bigint(20) NOT NULL,
  PRIMARY KEY (`key`),
  KEY `cache_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `cache_locks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `cache_locks` (
  `key` varchar(255) NOT NULL,
  `owner` varchar(255) NOT NULL,
  `expiration` bigint(20) NOT NULL,
  PRIMARY KEY (`key`),
  KEY `cache_locks_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_attribute_translations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_attribute_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_attribute_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(5) NOT NULL,
  `name` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_attribute_translations_attribute_id_locale_unique` (`catalogue_attribute_id`,`locale`),
  CONSTRAINT `catalogue_attribute_translations_attribute_id_foreign` FOREIGN KEY (`catalogue_attribute_id`) REFERENCES `catalogue_attributes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_attribute_value_option_translations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_attribute_value_option_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_attribute_value_option_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(5) NOT NULL,
  `value` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_attr_value_option_translations_option_id_locale_unique` (`catalogue_attribute_value_option_id`,`locale`),
  CONSTRAINT `catalogue_attr_value_option_translations_option_id_foreign` FOREIGN KEY (`catalogue_attribute_value_option_id`) REFERENCES `catalogue_attribute_value_options` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_attribute_value_options`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_attribute_value_options` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_attribute_id` bigint(20) unsigned NOT NULL,
  `value` varchar(255) NOT NULL,
  `value_numeric` double DEFAULT NULL,
  `unit` varchar(255) DEFAULT NULL,
  `color_code` mediumint(8) unsigned DEFAULT NULL,
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_attribute_value_options_attribute_id_value_unique` (`catalogue_attribute_id`,`value`),
  KEY `catalogue_attribute_value_options_legacy_id_index` (`legacy_id`),
  CONSTRAINT `catalogue_attribute_value_options_attribute_id_foreign` FOREIGN KEY (`catalogue_attribute_id`) REFERENCES `catalogue_attributes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_attribute_values`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_attribute_values` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_product_id` bigint(20) unsigned NOT NULL,
  `catalogue_attribute_id` bigint(20) unsigned NOT NULL,
  `catalogue_attribute_value_option_id` bigint(20) unsigned NOT NULL,
  `catalogue_product_variant_id` bigint(20) unsigned DEFAULT NULL,
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_attribute_values_product_variant_attr_option_unique` (`catalogue_product_id`,`catalogue_product_variant_id`,`catalogue_attribute_id`,`catalogue_attribute_value_option_id`),
  KEY `catalogue_attribute_values_attribute_id_foreign` (`catalogue_attribute_id`),
  KEY `catalogue_attribute_values_option_id_foreign` (`catalogue_attribute_value_option_id`),
  KEY `catalogue_attribute_values_variant_id_foreign` (`catalogue_product_variant_id`),
  CONSTRAINT `catalogue_attribute_values_attribute_id_foreign` FOREIGN KEY (`catalogue_attribute_id`) REFERENCES `catalogue_attributes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `catalogue_attribute_values_option_id_foreign` FOREIGN KEY (`catalogue_attribute_value_option_id`) REFERENCES `catalogue_attribute_value_options` (`id`) ON DELETE CASCADE,
  CONSTRAINT `catalogue_attribute_values_product_id_foreign` FOREIGN KEY (`catalogue_product_id`) REFERENCES `catalogue_products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `catalogue_attribute_values_variant_id_foreign` FOREIGN KEY (`catalogue_product_variant_id`) REFERENCES `catalogue_product_variants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_attributes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_attributes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) NOT NULL,
  `value_type` varchar(255) NOT NULL,
  `unit` varchar(255) DEFAULT NULL,
  `is_selectable` tinyint(1) NOT NULL DEFAULT 0,
  `is_multiple` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(255) NOT NULL,
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `component_index` tinyint(3) unsigned DEFAULT NULL,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_attributes_code_unique` (`code`),
  KEY `catalogue_attributes_parent_id_foreign` (`parent_id`),
  KEY `catalogue_attributes_legacy_id_index` (`legacy_id`),
  CONSTRAINT `catalogue_attributes_parent_id_foreign` FOREIGN KEY (`parent_id`) REFERENCES `catalogue_attributes` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  `tree_order` int(10) unsigned DEFAULT NULL,
  `price_table_order` int(10) unsigned DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `includes_subcategory_products` tinyint(1) NOT NULL DEFAULT 0,
  `show_on_homepage` tinyint(1) NOT NULL DEFAULT 0,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `slug` varchar(255) DEFAULT NULL,
  `icon` varchar(32) DEFAULT NULL,
  `icon_image` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_categories_slug_unique` (`slug`),
  KEY `catalogue_categories_parent_id_foreign` (`parent_id`),
  KEY `catalogue_categories_legacy_id_index` (`legacy_id`),
  CONSTRAINT `catalogue_categories_parent_id_foreign` FOREIGN KEY (`parent_id`) REFERENCES `catalogue_categories` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_category_filter`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_category_filter` (
  `catalogue_category_id` bigint(20) unsigned NOT NULL,
  `catalogue_attribute_id` bigint(20) unsigned NOT NULL,
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`catalogue_category_id`,`catalogue_attribute_id`),
  KEY `catalogue_category_filter_attribute_id_foreign` (`catalogue_attribute_id`),
  CONSTRAINT `catalogue_category_filter_attribute_id_foreign` FOREIGN KEY (`catalogue_attribute_id`) REFERENCES `catalogue_attributes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `catalogue_category_filter_category_id_foreign` FOREIGN KEY (`catalogue_category_id`) REFERENCES `catalogue_categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_category_images`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_category_images` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_category_id` bigint(20) unsigned NOT NULL,
  `path` varchar(255) NOT NULL,
  `original_filename` varchar(255) NOT NULL,
  `ext` varchar(8) NOT NULL,
  `width` int(10) unsigned DEFAULT NULL,
  `height` int(10) unsigned DEFAULT NULL,
  `size` int(10) unsigned DEFAULT NULL,
  `source` varchar(16) NOT NULL DEFAULT 'original',
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_category_images_catalogue_category_id_unique` (`catalogue_category_id`),
  UNIQUE KEY `catalogue_category_images_legacy_id_unique` (`legacy_id`),
  CONSTRAINT `catalogue_category_images_catalogue_category_id_foreign` FOREIGN KEY (`catalogue_category_id`) REFERENCES `catalogue_categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_category_product`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_category_product` (
  `catalogue_product_id` bigint(20) unsigned NOT NULL,
  `catalogue_category_id` bigint(20) unsigned NOT NULL,
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`catalogue_product_id`,`catalogue_category_id`),
  KEY `catalogue_category_product_category_sort_index` (`catalogue_category_id`,`sort`),
  CONSTRAINT `catalogue_category_product_catalogue_category_id_foreign` FOREIGN KEY (`catalogue_category_id`) REFERENCES `catalogue_categories` (`id`) ON DELETE CASCADE,
  CONSTRAINT `catalogue_category_product_catalogue_product_id_foreign` FOREIGN KEY (`catalogue_product_id`) REFERENCES `catalogue_products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_category_translations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_category_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_category_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(5) NOT NULL,
  `name` varchar(255) NOT NULL,
  `short_name` varchar(64) DEFAULT NULL,
  `summary` varchar(255) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `seo_title` varchar(255) DEFAULT NULL,
  `seo_description` text DEFAULT NULL,
  `seo_keywords` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_category_translations_category_id_locale_unique` (`catalogue_category_id`,`locale`),
  CONSTRAINT `catalogue_category_translations_catalogue_category_id_foreign` FOREIGN KEY (`catalogue_category_id`) REFERENCES `catalogue_categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_collection_products`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_collection_products` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_collection_id` bigint(20) unsigned NOT NULL,
  `catalogue_product_id` bigint(20) unsigned NOT NULL,
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  `legacy_id` varchar(96) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_collection_products_pair_unique` (`catalogue_collection_id`,`catalogue_product_id`),
  UNIQUE KEY `catalogue_collection_products_legacy_id_unique` (`legacy_id`),
  KEY `catalogue_collection_products_product_id_foreign` (`catalogue_product_id`),
  CONSTRAINT `catalogue_collection_products_collection_id_foreign` FOREIGN KEY (`catalogue_collection_id`) REFERENCES `catalogue_collections` (`id`) ON DELETE CASCADE,
  CONSTRAINT `catalogue_collection_products_product_id_foreign` FOREIGN KEY (`catalogue_product_id`) REFERENCES `catalogue_products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_collection_translations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_collection_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_collection_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(5) NOT NULL,
  `name` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_collection_translations_collection_locale_unique` (`catalogue_collection_id`,`locale`),
  CONSTRAINT `catalogue_collection_translations_collection_id_foreign` FOREIGN KEY (`catalogue_collection_id`) REFERENCES `catalogue_collections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_collections`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_collections` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `legacy_id` varchar(64) DEFAULT NULL,
  `slug` varchar(64) NOT NULL,
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_collections_slug_unique` (`slug`),
  UNIQUE KEY `catalogue_collections_legacy_id_unique` (`legacy_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `subject` varchar(16) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `subject_label` varchar(255) DEFAULT NULL,
  `type` varchar(16) NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `field` varchar(64) DEFAULT NULL,
  `label` varchar(255) DEFAULT NULL,
  `old_value` text DEFAULT NULL,
  `new_value` text DEFAULT NULL,
  `occurred_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `catalogue_events_actor_id_foreign` (`actor_id`),
  KEY `catalogue_events_subject_subject_id_occurred_at_index` (`subject`,`subject_id`,`occurred_at`),
  KEY `catalogue_events_subject_occurred_at_index` (`subject`,`occurred_at`),
  CONSTRAINT `catalogue_events_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_image_removals`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_image_removals` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `source` varchar(16) NOT NULL,
  `legacy_id` bigint(20) unsigned NOT NULL,
  `removed_at` timestamp NOT NULL,
  `removed_by` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_image_removals_source_legacy_id_unique` (`source`,`legacy_id`),
  KEY `catalogue_image_removals_removed_by_foreign` (`removed_by`),
  CONSTRAINT `catalogue_image_removals_removed_by_foreign` FOREIGN KEY (`removed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_images`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_images` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_product_id` bigint(20) unsigned NOT NULL,
  `path` varchar(255) NOT NULL,
  `original_filename` varchar(255) NOT NULL,
  `ext` varchar(8) NOT NULL,
  `width` int(10) unsigned DEFAULT NULL,
  `height` int(10) unsigned DEFAULT NULL,
  `size` int(10) unsigned DEFAULT NULL,
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `source` varchar(16) NOT NULL DEFAULT 'original',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_images_legacy_id_unique` (`legacy_id`),
  KEY `catalogue_images_product_id_sort_index` (`catalogue_product_id`,`sort`),
  CONSTRAINT `catalogue_images_catalogue_product_id_foreign` FOREIGN KEY (`catalogue_product_id`) REFERENCES `catalogue_products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_product_relations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_product_relations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_product_id` bigint(20) unsigned NOT NULL,
  `related_product_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(16) NOT NULL,
  `legacy_id` varchar(96) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_product_relations_directed_unique` (`catalogue_product_id`,`kind`,`related_product_id`),
  UNIQUE KEY `catalogue_product_relations_legacy_id_unique` (`legacy_id`),
  KEY `catalogue_product_relations_related_id_foreign` (`related_product_id`),
  CONSTRAINT `catalogue_product_relations_product_id_foreign` FOREIGN KEY (`catalogue_product_id`) REFERENCES `catalogue_products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `catalogue_product_relations_related_id_foreign` FOREIGN KEY (`related_product_id`) REFERENCES `catalogue_products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_product_tag`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_product_tag` (
  `catalogue_product_id` bigint(20) unsigned NOT NULL,
  `catalogue_tag_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`catalogue_product_id`,`catalogue_tag_id`),
  KEY `catalogue_product_tag_catalogue_tag_id_index` (`catalogue_tag_id`),
  CONSTRAINT `catalogue_product_tag_catalogue_product_id_foreign` FOREIGN KEY (`catalogue_product_id`) REFERENCES `catalogue_products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `catalogue_product_tag_catalogue_tag_id_foreign` FOREIGN KEY (`catalogue_tag_id`) REFERENCES `catalogue_tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_product_translations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_product_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_product_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(5) NOT NULL,
  `name` varchar(255) NOT NULL,
  `item_name` varchar(255) DEFAULT NULL,
  `summary` text DEFAULT NULL,
  `description` text DEFAULT NULL,
  `extra_info` text DEFAULT NULL,
  `seo_title` varchar(255) DEFAULT NULL,
  `seo_description` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_product_translations_product_id_locale_unique` (`catalogue_product_id`,`locale`),
  CONSTRAINT `catalogue_product_translations_catalogue_product_id_foreign` FOREIGN KEY (`catalogue_product_id`) REFERENCES `catalogue_products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_product_type_translations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_product_type_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_product_type_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(5) NOT NULL,
  `name` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_product_type_translations_type_id_locale_unique` (`catalogue_product_type_id`,`locale`),
  CONSTRAINT `catalogue_product_type_translations_type_id_foreign` FOREIGN KEY (`catalogue_product_type_id`) REFERENCES `catalogue_product_types` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_product_types`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_product_types` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) NOT NULL,
  `icon` varchar(255) DEFAULT NULL,
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_product_types_code_unique` (`code`),
  KEY `catalogue_product_types_legacy_id_index` (`legacy_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_product_variants`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_product_variants` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_product_id` bigint(20) unsigned NOT NULL,
  `condition` varchar(255) NOT NULL,
  `article` varchar(64) DEFAULT NULL,
  `barcode` varchar(64) DEFAULT NULL,
  `price` decimal(15,2) DEFAULT NULL,
  `is_available` tinyint(1) NOT NULL DEFAULT 1,
  `stock` int(10) unsigned DEFAULT NULL,
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_product_variants_legacy_id_unique` (`legacy_id`),
  KEY `catalogue_product_variants_catalogue_product_id_sort_index` (`catalogue_product_id`,`sort`),
  KEY `catalogue_product_variants_article_index` (`article`),
  KEY `catalogue_product_variants_barcode_index` (`barcode`),
  CONSTRAINT `catalogue_product_variants_catalogue_product_id_foreign` FOREIGN KEY (`catalogue_product_id`) REFERENCES `catalogue_products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_products`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_products` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_category_id` bigint(20) unsigned DEFAULT NULL,
  `catalogue_product_type_id` bigint(20) unsigned DEFAULT NULL,
  `slug` varchar(255) NOT NULL,
  `short_name` varchar(64) DEFAULT NULL,
  `board_sort` smallint(5) unsigned DEFAULT NULL,
  `is_rentable` tinyint(1) NOT NULL DEFAULT 1,
  `is_published` tinyint(1) NOT NULL DEFAULT 0,
  `video_url` varchar(255) DEFAULT NULL,
  `main_variant_id` bigint(20) unsigned DEFAULT NULL,
  `min_rental_days` int(10) unsigned DEFAULT NULL,
  `servicing_days` int(10) unsigned NOT NULL,
  `tracks_units` tinyint(1) NOT NULL DEFAULT 0,
  `fleet_capacity` int(10) unsigned DEFAULT NULL,
  `deposit_amount` decimal(15,2) DEFAULT NULL,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_products_slug_unique` (`slug`),
  KEY `catalogue_products_catalogue_category_id_foreign` (`catalogue_category_id`),
  KEY `catalogue_products_legacy_id_index` (`legacy_id`),
  KEY `catalogue_products_catalogue_product_type_id_foreign` (`catalogue_product_type_id`),
  KEY `catalogue_products_main_variant_id_foreign` (`main_variant_id`),
  CONSTRAINT `catalogue_products_catalogue_category_id_foreign` FOREIGN KEY (`catalogue_category_id`) REFERENCES `catalogue_categories` (`id`),
  CONSTRAINT `catalogue_products_catalogue_product_type_id_foreign` FOREIGN KEY (`catalogue_product_type_id`) REFERENCES `catalogue_product_types` (`id`),
  CONSTRAINT `catalogue_products_main_variant_id_foreign` FOREIGN KEY (`main_variant_id`) REFERENCES `catalogue_product_variants` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_tag_translations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_tag_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_tag_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(5) NOT NULL,
  `name` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_tag_translations_tag_id_locale_unique` (`catalogue_tag_id`,`locale`),
  CONSTRAINT `catalogue_tag_translations_tag_id_foreign` FOREIGN KEY (`catalogue_tag_id`) REFERENCES `catalogue_tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_tags`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_tags` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_tags_legacy_id_unique` (`legacy_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_type_attribute`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_type_attribute` (
  `catalogue_product_type_id` bigint(20) unsigned NOT NULL,
  `catalogue_attribute_id` bigint(20) unsigned NOT NULL,
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`catalogue_product_type_id`,`catalogue_attribute_id`),
  KEY `catalogue_type_attribute_attribute_id_foreign` (`catalogue_attribute_id`),
  CONSTRAINT `catalogue_type_attribute_attribute_id_foreign` FOREIGN KEY (`catalogue_attribute_id`) REFERENCES `catalogue_attributes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `catalogue_type_attribute_type_id_foreign` FOREIGN KEY (`catalogue_product_type_id`) REFERENCES `catalogue_product_types` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_variant_image`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_variant_image` (
  `catalogue_product_variant_id` bigint(20) unsigned NOT NULL,
  `catalogue_image_id` bigint(20) unsigned NOT NULL,
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`catalogue_product_variant_id`,`catalogue_image_id`),
  KEY `catalogue_variant_image_catalogue_image_id_foreign` (`catalogue_image_id`),
  KEY `catalogue_variant_image_variant_id_sort_index` (`catalogue_product_variant_id`,`sort`),
  CONSTRAINT `catalogue_variant_image_catalogue_image_id_foreign` FOREIGN KEY (`catalogue_image_id`) REFERENCES `catalogue_images` (`id`) ON DELETE CASCADE,
  CONSTRAINT `catalogue_variant_image_catalogue_product_variant_id_foreign` FOREIGN KEY (`catalogue_product_variant_id`) REFERENCES `catalogue_product_variants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_variant_stocks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_variant_stocks` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_product_variant_id` bigint(20) unsigned NOT NULL,
  `location_id` bigint(20) unsigned NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_variant_stocks_variant_id_location_id_unique` (`catalogue_product_variant_id`,`location_id`),
  KEY `catalogue_variant_stocks_location_id_foreign` (`location_id`),
  CONSTRAINT `catalogue_variant_stocks_catalogue_product_variant_id_foreign` FOREIGN KEY (`catalogue_product_variant_id`) REFERENCES `catalogue_product_variants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `catalogue_variant_stocks_location_id_foreign` FOREIGN KEY (`location_id`) REFERENCES `locations` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_variant_supplier_stocks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_variant_supplier_stocks` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_product_variant_id` bigint(20) unsigned NOT NULL,
  `supplier_id` bigint(20) unsigned NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `synced_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_variant_supplier_stocks_variant_supplier_unique` (`catalogue_product_variant_id`,`supplier_id`),
  KEY `catalogue_variant_supplier_stocks_supplier_id_foreign` (`supplier_id`),
  CONSTRAINT `catalogue_variant_supplier_stocks_supplier_id_foreign` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
  CONSTRAINT `catalogue_variant_supplier_stocks_variant_id_foreign` FOREIGN KEY (`catalogue_product_variant_id`) REFERENCES `catalogue_product_variants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `catalogue_variant_translations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `catalogue_variant_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_product_variant_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(5) NOT NULL,
  `name` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `catalogue_variant_translations_variant_id_locale_unique` (`catalogue_product_variant_id`,`locale`),
  CONSTRAINT `catalogue_variant_translations_variant_id_foreign` FOREIGN KEY (`catalogue_product_variant_id`) REFERENCES `catalogue_product_variants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `client_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `client_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `client_id` bigint(20) unsigned NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `order_id` bigint(20) unsigned DEFAULT NULL,
  `field` varchar(16) NOT NULL,
  `old_value` varchar(255) DEFAULT NULL,
  `new_value` varchar(255) DEFAULT NULL,
  `occurred_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `client_events_actor_id_foreign` (`actor_id`),
  KEY `client_events_order_id_foreign` (`order_id`),
  KEY `client_events_client_id_occurred_at_index` (`client_id`,`occurred_at`),
  CONSTRAINT `client_events_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `client_events_client_id_foreign` FOREIGN KEY (`client_id`) REFERENCES `clients` (`id`),
  CONSTRAINT `client_events_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `client_legacy_links`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `client_legacy_links` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `client_id` bigint(20) unsigned NOT NULL,
  `source` varchar(16) NOT NULL,
  `legacy_contact_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_legacy_links_source_legacy_contact_id_unique` (`source`,`legacy_contact_id`),
  KEY `client_legacy_links_client_id_foreign` (`client_id`),
  CONSTRAINT `client_legacy_links_client_id_foreign` FOREIGN KEY (`client_id`) REFERENCES `clients` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `clients`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `clients` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) DEFAULT NULL,
  `phone` varchar(255) DEFAULT NULL,
  `phone_key` varchar(9) DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `city` varchar(255) DEFAULT NULL,
  `street` varchar(255) DEFAULT NULL,
  `region` varchar(255) DEFAULT NULL,
  `zip` varchar(255) DEFAULT NULL,
  `country` varchar(255) DEFAULT NULL,
  `np_branch` varchar(255) DEFAULT NULL,
  `source_site` varchar(16) NOT NULL,
  `comment` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `clients_phone_key_index` (`phone_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `customer_account_client`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `customer_account_client` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `customer_account_id` bigint(20) unsigned NOT NULL,
  `client_id` bigint(20) unsigned NOT NULL,
  `claim_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `customer_account_client_client_id_unique` (`client_id`),
  KEY `customer_account_client_customer_account_id_foreign` (`customer_account_id`),
  KEY `customer_account_client_claim_id_foreign` (`claim_id`),
  CONSTRAINT `customer_account_client_claim_id_foreign` FOREIGN KEY (`claim_id`) REFERENCES `account_claims` (`id`),
  CONSTRAINT `customer_account_client_client_id_foreign` FOREIGN KEY (`client_id`) REFERENCES `clients` (`id`) ON DELETE CASCADE,
  CONSTRAINT `customer_account_client_customer_account_id_foreign` FOREIGN KEY (`customer_account_id`) REFERENCES `customer_accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `customer_account_password_reset_tokens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `customer_account_password_reset_tokens` (
  `email` varchar(255) NOT NULL,
  `token` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `customer_accounts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `customer_accounts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `remember_token` varchar(100) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `customer_accounts_email_unique` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `deposits`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `deposits` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(16) NOT NULL,
  `status` varchar(32) NOT NULL,
  `expected_amount` decimal(15,2) DEFAULT NULL,
  `held_amount` decimal(15,2) DEFAULT NULL,
  `held_at` timestamp NULL DEFAULT NULL,
  `held_by` bigint(20) unsigned DEFAULT NULL,
  `returned_amount` decimal(15,2) DEFAULT NULL,
  `returned_at` timestamp NULL DEFAULT NULL,
  `returned_by` bigint(20) unsigned DEFAULT NULL,
  `withheld_amount` decimal(15,2) DEFAULT NULL,
  `withheld_reason` text DEFAULT NULL,
  `withheld_fleet_unit_id` bigint(20) unsigned DEFAULT NULL,
  `document_kind` varchar(64) DEFAULT NULL,
  `card_mask` varchar(32) DEFAULT NULL,
  `card_token` varchar(255) DEFAULT NULL,
  `provider_operation_id` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `deposits_held_by_foreign` (`held_by`),
  KEY `deposits_returned_by_foreign` (`returned_by`),
  KEY `deposits_withheld_fleet_unit_id_foreign` (`withheld_fleet_unit_id`),
  KEY `deposits_order_id_index` (`order_id`),
  KEY `deposits_status_index` (`status`),
  CONSTRAINT `deposits_held_by_foreign` FOREIGN KEY (`held_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `deposits_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `deposits_returned_by_foreign` FOREIGN KEY (`returned_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `deposits_withheld_fleet_unit_id_foreign` FOREIGN KEY (`withheld_fleet_unit_id`) REFERENCES `fleet_units` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `dev_login_links`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `dev_login_links` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `used_ip` varchar(45) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `dev_login_links_token_hash_unique` (`token_hash`),
  KEY `dev_login_links_user_id_foreign` (`user_id`),
  CONSTRAINT `dev_login_links_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `failed_jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `failed_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `uuid` varchar(255) NOT NULL,
  `connection` varchar(255) NOT NULL,
  `queue` varchar(255) NOT NULL,
  `payload` longtext NOT NULL,
  `exception` longtext NOT NULL,
  `failed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `failed_jobs_uuid_unique` (`uuid`),
  KEY `failed_jobs_connection_queue_failed_at_index` (`connection`,`queue`,`failed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `fleet_unit_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `fleet_unit_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fleet_unit_id` bigint(20) unsigned NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `location_id` bigint(20) unsigned NOT NULL,
  `type` varchar(255) NOT NULL,
  `occurred_at` timestamp NOT NULL,
  `from_status` varchar(255) DEFAULT NULL,
  `to_status` varchar(255) NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fleet_unit_events_fleet_unit_id_foreign` (`fleet_unit_id`),
  KEY `fleet_unit_events_actor_id_foreign` (`actor_id`),
  KEY `fleet_unit_events_location_id_foreign` (`location_id`),
  CONSTRAINT `fleet_unit_events_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fleet_unit_events_fleet_unit_id_foreign` FOREIGN KEY (`fleet_unit_id`) REFERENCES `fleet_units` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fleet_unit_events_location_id_foreign` FOREIGN KEY (`location_id`) REFERENCES `locations` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `fleet_units`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `fleet_units` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_product_id` bigint(20) unsigned NOT NULL,
  `inventory_no` varchar(255) NOT NULL,
  `catalogue_product_variant_id` bigint(20) unsigned DEFAULT NULL,
  `condition_note` varchar(255) DEFAULT NULL,
  `current_location_id` bigint(20) unsigned NOT NULL,
  `status` varchar(255) NOT NULL,
  `acquired_at` date DEFAULT NULL,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `fleet_units_inventory_no_unique` (`inventory_no`),
  KEY `fleet_units_catalogue_product_id_foreign` (`catalogue_product_id`),
  KEY `fleet_units_current_location_id_foreign` (`current_location_id`),
  KEY `fleet_units_legacy_id_index` (`legacy_id`),
  KEY `fleet_units_catalogue_product_variant_id_foreign` (`catalogue_product_variant_id`),
  CONSTRAINT `fleet_units_catalogue_product_id_foreign` FOREIGN KEY (`catalogue_product_id`) REFERENCES `catalogue_products` (`id`),
  CONSTRAINT `fleet_units_catalogue_product_variant_id_foreign` FOREIGN KEY (`catalogue_product_variant_id`) REFERENCES `catalogue_product_variants` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fleet_units_current_location_id_foreign` FOREIGN KEY (`current_location_id`) REFERENCES `locations` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `job_batches`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_batches` (
  `id` varchar(255) NOT NULL,
  `name` varchar(255) NOT NULL,
  `total_jobs` int(11) NOT NULL,
  `pending_jobs` int(11) NOT NULL,
  `failed_jobs` int(11) NOT NULL,
  `failed_job_ids` longtext NOT NULL,
  `options` mediumtext DEFAULT NULL,
  `cancelled_at` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `finished_at` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `queue` varchar(255) NOT NULL,
  `payload` longtext NOT NULL,
  `attempts` smallint(5) unsigned NOT NULL,
  `reserved_at` int(10) unsigned DEFAULT NULL,
  `available_at` int(10) unsigned NOT NULL,
  `created_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `jobs_queue_index` (`queue`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `locations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `locations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(255) NOT NULL,
  `name` varchar(255) NOT NULL,
  `role` varchar(16) NOT NULL,
  `address` varchar(255) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `locations_legacy_id_index` (`legacy_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `migrations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) NOT NULL,
  `batch` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=165 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `nova_poshta_branches`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `nova_poshta_branches` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ref` char(36) NOT NULL,
  `city_ref` char(36) NOT NULL,
  `number` int(10) unsigned NOT NULL DEFAULT 0,
  `name` varchar(255) NOT NULL,
  `name_ru` varchar(255) DEFAULT NULL,
  `address` varchar(255) DEFAULT NULL,
  `address_ru` varchar(255) DEFAULT NULL,
  `load_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `nova_poshta_branches_ref_unique` (`ref`),
  KEY `nova_poshta_branches_city_number_index` (`city_ref`,`number`),
  CONSTRAINT `nova_poshta_branches_city_ref_foreign` FOREIGN KEY (`city_ref`) REFERENCES `nova_poshta_cities` (`ref`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `nova_poshta_cities`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `nova_poshta_cities` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ref` char(36) NOT NULL,
  `name` varchar(255) NOT NULL,
  `name_ru` varchar(255) DEFAULT NULL,
  `area` varchar(255) DEFAULT NULL,
  `load_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `nova_poshta_cities_ref_unique` (`ref`),
  KEY `nova_poshta_cities_name_index` (`name`),
  KEY `nova_poshta_cities_name_ru_index` (`name_ru`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `nova_poshta_loads`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `nova_poshta_loads` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `finished_at` timestamp NULL DEFAULT NULL,
  `cities` int(10) unsigned NOT NULL DEFAULT 0,
  `branches` int(10) unsigned NOT NULL DEFAULT 0,
  `pages_failed` smallint(5) unsigned NOT NULL DEFAULT 0,
  `failed_pages` text DEFAULT NULL,
  `failed_why` text DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `occupancies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `occupancies` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_product_id` bigint(20) unsigned NOT NULL,
  `fleet_unit_id` bigint(20) unsigned DEFAULT NULL,
  `location_id` bigint(20) unsigned NOT NULL,
  `cause` varchar(255) NOT NULL,
  `booking_id` bigint(20) unsigned DEFAULT NULL,
  `planned_from` date NOT NULL,
  `planned_to` date NOT NULL,
  `actual_from` timestamp NULL DEFAULT NULL,
  `actual_to` timestamp NULL DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `occupancies_fleet_unit_id_foreign` (`fleet_unit_id`),
  KEY `occupancies_location_id_foreign` (`location_id`),
  KEY `occupancies_booking_id_foreign` (`booking_id`),
  KEY `occupancies_availability_index` (`catalogue_product_id`,`location_id`,`planned_from`,`planned_to`),
  CONSTRAINT `occupancies_booking_id_foreign` FOREIGN KEY (`booking_id`) REFERENCES `rental_bookings` (`id`) ON DELETE SET NULL,
  CONSTRAINT `occupancies_catalogue_product_id_foreign` FOREIGN KEY (`catalogue_product_id`) REFERENCES `catalogue_products` (`id`),
  CONSTRAINT `occupancies_fleet_unit_id_foreign` FOREIGN KEY (`fleet_unit_id`) REFERENCES `fleet_units` (`id`) ON DELETE SET NULL,
  CONSTRAINT `occupancies_location_id_foreign` FOREIGN KEY (`location_id`) REFERENCES `locations` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `order_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `order_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `type` varchar(16) NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `from_status` varchar(16) DEFAULT NULL,
  `to_status` varchar(16) DEFAULT NULL,
  `occurred_at` timestamp NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `legacy_actor_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_events_legacy_id_unique` (`legacy_id`),
  KEY `order_events_order_id_foreign` (`order_id`),
  KEY `order_events_actor_id_foreign` (`actor_id`),
  KEY `order_events_legacy_actor_id_index` (`legacy_actor_id`),
  CONSTRAINT `order_events_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `order_events_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `order_events_transition_has_target` CHECK (`from_status` is null or `to_status` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `order_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `order_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `catalogue_product_id` bigint(20) unsigned DEFAULT NULL,
  `catalogue_product_variant_id` bigint(20) unsigned DEFAULT NULL,
  `variant_role` varchar(16) DEFAULT NULL,
  `rental_booking_id` bigint(20) unsigned DEFAULT NULL,
  `kind` varchar(16) NOT NULL,
  `name_snapshot` varchar(255) NOT NULL,
  `unit_price` decimal(15,4) NOT NULL,
  `quantity` decimal(15,3) NOT NULL,
  `total_price` decimal(15,4) NOT NULL,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `order_items_order_id_foreign` (`order_id`),
  KEY `order_items_catalogue_product_id_foreign` (`catalogue_product_id`),
  KEY `order_items_catalogue_product_variant_id_foreign` (`catalogue_product_variant_id`),
  KEY `order_items_rental_booking_id_foreign` (`rental_booking_id`),
  KEY `order_items_legacy_id_index` (`legacy_id`),
  CONSTRAINT `order_items_catalogue_product_id_foreign` FOREIGN KEY (`catalogue_product_id`) REFERENCES `catalogue_products` (`id`),
  CONSTRAINT `order_items_catalogue_product_variant_id_foreign` FOREIGN KEY (`catalogue_product_variant_id`) REFERENCES `catalogue_product_variants` (`id`),
  CONSTRAINT `order_items_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `order_items_rental_booking_id_foreign` FOREIGN KEY (`rental_booking_id`) REFERENCES `rental_bookings` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `order_notices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `order_notices` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned DEFAULT NULL,
  `customer_account_id` bigint(20) unsigned DEFAULT NULL,
  `moment` varchar(16) NOT NULL,
  `recipient` varchar(16) NOT NULL,
  `state` varchar(16) NOT NULL,
  `channel` varchar(16) DEFAULT NULL,
  `failure` varchar(120) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `settled_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_notices_order_id_moment_recipient_unique` (`order_id`,`moment`,`recipient`),
  KEY `order_notices_state_index` (`state`),
  KEY `order_notices_customer_account_id_foreign` (`customer_account_id`),
  CONSTRAINT `order_notices_customer_account_id_foreign` FOREIGN KEY (`customer_account_id`) REFERENCES `customer_accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `order_notices_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `order_number_lock`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `order_number_lock` (
  `id` tinyint(3) unsigned NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `order_status_labels`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `order_status_labels` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(16) NOT NULL,
  `name_uk` varchar(255) DEFAULT NULL,
  `name_ru` varchar(255) DEFAULT NULL,
  `color` varchar(16) DEFAULT NULL,
  `icon` varchar(64) DEFAULT NULL,
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `order_status_labels_code_unique` (`code`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `orders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` bigint(20) unsigned DEFAULT NULL,
  `site` varchar(16) NOT NULL,
  `customer_id` bigint(20) unsigned NOT NULL,
  `placed_by_account_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(16) NOT NULL,
  `channel` varchar(16) DEFAULT NULL,
  `locale` varchar(5) DEFAULT NULL,
  `pickup_location_id` bigint(20) unsigned DEFAULT NULL,
  `return_location_id` bigint(20) unsigned DEFAULT NULL,
  `currency` varchar(3) NOT NULL,
  `total_amount` decimal(15,4) NOT NULL,
  `discount_amount` decimal(15,4) NOT NULL,
  `discount_reason` varchar(16) DEFAULT NULL,
  `shipping_amount` decimal(15,4) NOT NULL,
  `delivery_method` varchar(16) DEFAULT NULL,
  `delivery_city` varchar(255) DEFAULT NULL,
  `delivery_city_ref` varchar(36) DEFAULT NULL,
  `delivery_branch_name` varchar(255) DEFAULT NULL,
  `delivery_branch_ref` varchar(36) DEFAULT NULL,
  `delivery_branch_address` varchar(500) DEFAULT NULL,
  `delivery_address` varchar(500) DEFAULT NULL,
  `comment` text DEFAULT NULL,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deposit_document_percent` tinyint(3) unsigned DEFAULT NULL,
  `deposit_documents` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`deposit_documents`)),
  `deposit_forms` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`deposit_forms`)),
  `deposit_custom_amount` decimal(15,2) DEFAULT NULL,
  `deposit_custom_note` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `orders_number_unique` (`number`),
  KEY `orders_pickup_location_id_foreign` (`pickup_location_id`),
  KEY `orders_return_location_id_foreign` (`return_location_id`),
  KEY `orders_customer_id_index` (`customer_id`),
  KEY `orders_status_index` (`status`),
  KEY `orders_legacy_id_index` (`legacy_id`),
  KEY `orders_placed_by_account_id_foreign` (`placed_by_account_id`),
  CONSTRAINT `orders_customer_id_foreign` FOREIGN KEY (`customer_id`) REFERENCES `clients` (`id`),
  CONSTRAINT `orders_pickup_location_id_foreign` FOREIGN KEY (`pickup_location_id`) REFERENCES `locations` (`id`),
  CONSTRAINT `orders_placed_by_account_id_foreign` FOREIGN KEY (`placed_by_account_id`) REFERENCES `customer_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `orders_return_location_id_foreign` FOREIGN KEY (`return_location_id`) REFERENCES `locations` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `password_reset_tokens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `password_reset_tokens` (
  `email` varchar(255) NOT NULL,
  `token` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rental_booking_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `rental_booking_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` bigint(20) unsigned NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `location_id` bigint(20) unsigned NOT NULL,
  `from_status` varchar(255) DEFAULT NULL,
  `to_status` varchar(255) NOT NULL,
  `occurred_at` timestamp NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `rental_booking_events_booking_id_foreign` (`booking_id`),
  KEY `rental_booking_events_actor_id_foreign` (`actor_id`),
  KEY `rental_booking_events_location_id_foreign` (`location_id`),
  CONSTRAINT `rental_booking_events_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `rental_booking_events_booking_id_foreign` FOREIGN KEY (`booking_id`) REFERENCES `rental_bookings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `rental_booking_events_location_id_foreign` FOREIGN KEY (`location_id`) REFERENCES `locations` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rental_booking_offers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `rental_booking_offers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` bigint(20) unsigned NOT NULL,
  `offered` varchar(255) NOT NULL,
  `offered_at` timestamp NOT NULL,
  `offered_by` bigint(20) unsigned NOT NULL,
  `answer` varchar(16) DEFAULT NULL,
  `answered_at` timestamp NULL DEFAULT NULL,
  `answered_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `rental_booking_offers_booking_id_foreign` (`booking_id`),
  KEY `rental_booking_offers_offered_by_foreign` (`offered_by`),
  KEY `rental_booking_offers_answered_by_foreign` (`answered_by`),
  CONSTRAINT `rental_booking_offers_answered_by_foreign` FOREIGN KEY (`answered_by`) REFERENCES `users` (`id`),
  CONSTRAINT `rental_booking_offers_booking_id_foreign` FOREIGN KEY (`booking_id`) REFERENCES `rental_bookings` (`id`),
  CONSTRAINT `rental_booking_offers_offered_by_foreign` FOREIGN KEY (`offered_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rental_booking_price_changes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `rental_booking_price_changes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` bigint(20) unsigned NOT NULL,
  `was_total` decimal(15,4) NOT NULL,
  `now_total` decimal(15,4) NOT NULL,
  `reason` varchar(16) NOT NULL,
  `actor_id` bigint(20) unsigned NOT NULL,
  `changed_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `rental_booking_price_changes_actor_id_foreign` (`actor_id`),
  KEY `rental_booking_price_changes_booking_id_reason_index` (`booking_id`,`reason`),
  CONSTRAINT `rental_booking_price_changes_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`),
  CONSTRAINT `rental_booking_price_changes_booking_id_foreign` FOREIGN KEY (`booking_id`) REFERENCES `rental_bookings` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rental_booking_refunds`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `rental_booking_refunds` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` bigint(20) unsigned NOT NULL,
  `amount` decimal(15,2) NOT NULL,
  `refunded_at` timestamp NOT NULL,
  `refunded_by` bigint(20) unsigned NOT NULL,
  `reason` varchar(16) NOT NULL DEFAULT 'cancellation',
  `note` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `rental_booking_refunds_booking_id_foreign` (`booking_id`),
  KEY `rental_booking_refunds_refunded_by_foreign` (`refunded_by`),
  CONSTRAINT `rental_booking_refunds_booking_id_foreign` FOREIGN KEY (`booking_id`) REFERENCES `rental_bookings` (`id`),
  CONSTRAINT `rental_booking_refunds_refunded_by_foreign` FOREIGN KEY (`refunded_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rental_bookings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `rental_bookings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `catalogue_product_id` bigint(20) unsigned DEFAULT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `date_from` date NOT NULL,
  `date_to` date NOT NULL,
  `billed_days` int(10) unsigned NOT NULL,
  `is_weekend` tinyint(1) NOT NULL,
  `unit_price` decimal(15,4) NOT NULL,
  `total_price` decimal(15,4) NOT NULL,
  `deposit_amount` decimal(15,2) DEFAULT NULL,
  `status` varchar(255) NOT NULL,
  `cancellation_kind` varchar(16) DEFAULT NULL,
  `channel` varchar(255) DEFAULT NULL,
  `pickup_location_id` bigint(20) unsigned NOT NULL,
  `return_location_id` bigint(20) unsigned NOT NULL,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `rental_bookings_catalogue_product_id_foreign` (`catalogue_product_id`),
  KEY `rental_bookings_pickup_location_id_foreign` (`pickup_location_id`),
  KEY `rental_bookings_return_location_id_foreign` (`return_location_id`),
  KEY `rental_bookings_order_id_index` (`order_id`),
  KEY `rental_bookings_legacy_id_index` (`legacy_id`),
  CONSTRAINT `rental_bookings_catalogue_product_id_foreign` FOREIGN KEY (`catalogue_product_id`) REFERENCES `catalogue_products` (`id`),
  CONSTRAINT `rental_bookings_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `rental_bookings_pickup_location_id_foreign` FOREIGN KEY (`pickup_location_id`) REFERENCES `locations` (`id`),
  CONSTRAINT `rental_bookings_return_location_id_foreign` FOREIGN KEY (`return_location_id`) REFERENCES `locations` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rental_lost_demand`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `rental_lost_demand` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_product_id` bigint(20) unsigned NOT NULL,
  `date_from` date NOT NULL,
  `date_to` date NOT NULL,
  `asked` int(10) unsigned NOT NULL COMMENT 'shown: how many the request asked for',
  `taken` int(10) unsigned NOT NULL COMMENT 'shown: how many the overlapping bookings took at their busiest day',
  `capacity` int(10) unsigned DEFAULT NULL COMMENT 'shown: how many the shop has; NULL = capacity unknown',
  `shortfall` int(10) unsigned DEFAULT NULL COMMENT 'shown: asked + taken - capacity, never negative; NULL = unknown, not zero',
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `rental_lost_demand_catalogue_product_id_foreign` (`catalogue_product_id`),
  KEY `rental_lost_demand_actor_id_foreign` (`actor_id`),
  KEY `lost_demand_report` (`created_at`,`catalogue_product_id`),
  CONSTRAINT `rental_lost_demand_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`),
  CONSTRAINT `rental_lost_demand_catalogue_product_id_foreign` FOREIGN KEY (`catalogue_product_id`) REFERENCES `catalogue_products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rental_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `rental_settings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `blocked_dates` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`blocked_dates`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rental_shop_setting_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `rental_shop_setting_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `field` varchar(32) NOT NULL,
  `occurred_at` timestamp NOT NULL,
  `note` text NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `rental_shop_setting_events_actor_id_foreign` (`actor_id`),
  KEY `rental_shop_setting_events_occurred_at_index` (`occurred_at`),
  CONSTRAINT `rental_shop_setting_events_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rental_shop_setting_translations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `rental_shop_setting_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `rental_shop_setting_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(5) NOT NULL,
  `name` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `terms_delivery` varchar(255) DEFAULT NULL,
  `terms_payment` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `rental_shop_setting_translations_unique` (`rental_shop_setting_id`,`locale`),
  CONSTRAINT `rental_shop_setting_translations_rental_shop_setting_id_foreign` FOREIGN KEY (`rental_shop_setting_id`) REFERENCES `rental_shop_settings` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rental_shop_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `rental_shop_settings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `phone` varchar(64) NOT NULL,
  `sender_email` varchar(255) NOT NULL,
  `hours_mode` varchar(16) NOT NULL,
  `hours_days` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`hours_days`)),
  `hours_from` varchar(5) NOT NULL,
  `hours_to` varchar(5) NOT NULL,
  `order_number_format` varchar(64) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deposit_document_percent` tinyint(3) unsigned NOT NULL DEFAULT 50,
  `deposit_documents` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '["Водійські права","Закордонний паспорт (біометричний)"]' CHECK (json_valid(`deposit_documents`)),
  `deposit_forms` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '["Готівка","Переказ на рахунок"]' CHECK (json_valid(`deposit_forms`)),
  `term_format` varchar(16) NOT NULL DEFAULT 'year_once',
  `term_days_place` varchar(16) NOT NULL DEFAULT 'under',
  `list_grid` varchar(16) NOT NULL DEFAULT 'rows',
  `term_tones` tinyint(1) NOT NULL DEFAULT 1,
  `term_repeat` varchar(16) NOT NULL DEFAULT 'each',
  `weekend_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `brand_mark` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rental_tariff_tiers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `rental_tariff_tiers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `tariff_id` bigint(20) unsigned NOT NULL,
  `day` smallint(5) unsigned NOT NULL,
  `price` decimal(12,2) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `rental_tariff_tiers_tariff_id_day_unique` (`tariff_id`,`day`),
  CONSTRAINT `rental_tariff_tiers_tariff_id_foreign` FOREIGN KEY (`tariff_id`) REFERENCES `rental_tariffs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rental_tariffs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `rental_tariffs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `catalogue_product_id` bigint(20) unsigned NOT NULL,
  `currency` varchar(3) NOT NULL,
  `price_next` decimal(12,2) NOT NULL,
  `tier_count` smallint(5) unsigned NOT NULL DEFAULT 14,
  `weekend_mode` varchar(255) DEFAULT NULL,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `rental_tariffs_catalogue_product_id_foreign` (`catalogue_product_id`),
  KEY `rental_tariffs_legacy_id_index` (`legacy_id`),
  CONSTRAINT `rental_tariffs_catalogue_product_id_foreign` FOREIGN KEY (`catalogue_product_id`) REFERENCES `catalogue_products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `role_powers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `role_powers` (
  `role` varchar(16) NOT NULL,
  `power` varchar(16) NOT NULL,
  PRIMARY KEY (`role`,`power`),
  CONSTRAINT `role_powers_role_foreign` FOREIGN KEY (`role`) REFERENCES `roles` (`code`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `roles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `roles` (
  `code` varchar(16) NOT NULL,
  `name` varchar(100) NOT NULL,
  `is_builtin` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `sessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `sessions` (
  `id` varchar(255) NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `payload` longtext NOT NULL,
  `last_activity` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `sessions_user_id_index` (`user_id`),
  KEY `sessions_last_activity_index` (`last_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `static_page_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `static_page_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `static_page_id` bigint(20) unsigned DEFAULT NULL,
  `page_label` varchar(255) NOT NULL,
  `type` varchar(16) NOT NULL,
  `occurred_at` timestamp NOT NULL,
  `note` text NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `static_page_events_actor_id_foreign` (`actor_id`),
  KEY `static_page_events_static_page_id_foreign` (`static_page_id`),
  KEY `static_page_events_occurred_at_index` (`occurred_at`),
  CONSTRAINT `static_page_events_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `static_page_events_static_page_id_foreign` FOREIGN KEY (`static_page_id`) REFERENCES `static_pages` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `static_page_translations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `static_page_translations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `static_page_id` bigint(20) unsigned NOT NULL,
  `locale` varchar(5) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `name` varchar(255) NOT NULL,
  `title` varchar(255) NOT NULL DEFAULT '',
  `description` text DEFAULT NULL,
  `content` mediumtext NOT NULL,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `static_page_translations_page_id_locale_unique` (`static_page_id`,`locale`),
  UNIQUE KEY `static_page_translations_locale_slug_unique` (`locale`,`slug`),
  UNIQUE KEY `static_page_translations_legacy_id_unique` (`legacy_id`),
  CONSTRAINT `static_page_translations_page_id_foreign` FOREIGN KEY (`static_page_id`) REFERENCES `static_pages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `static_pages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `static_pages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `is_published` tinyint(1) NOT NULL DEFAULT 0,
  `in_info_strip` tinyint(1) NOT NULL DEFAULT 0,
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `ours_since` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `static_pages_legacy_id_unique` (`legacy_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `stock_sync_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_sync_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `stock_sync_run_id` bigint(20) unsigned NOT NULL,
  `stock_sync_supplier_id` bigint(20) unsigned NOT NULL,
  `row_number` int(10) unsigned NOT NULL DEFAULT 0,
  `match_key` varchar(64) NOT NULL DEFAULT '',
  `barcode` varchar(64) NOT NULL DEFAULT '',
  `vendor_code` varchar(64) NOT NULL DEFAULT '',
  `name` varchar(255) NOT NULL DEFAULT '',
  `brand` varchar(100) NOT NULL DEFAULT '',
  `color` varchar(100) NOT NULL DEFAULT '',
  `size` varchar(50) NOT NULL DEFAULT '',
  `price` decimal(15,4) NOT NULL DEFAULT 0.0000,
  `price_opt` decimal(15,4) NOT NULL DEFAULT 0.0000,
  `quantity` int(10) unsigned NOT NULL DEFAULT 0,
  `catalogue_product_id` bigint(20) unsigned DEFAULT NULL,
  `catalogue_product_variant_id` bigint(20) unsigned DEFAULT NULL,
  `used_variant_id` bigint(20) unsigned DEFAULT NULL,
  `used_price` decimal(15,4) NOT NULL DEFAULT 0.0000,
  `status` varchar(16) NOT NULL DEFAULT 'unmatched',
  `message` varchar(255) NOT NULL DEFAULT '',
  `stock_from` int(11) DEFAULT NULL,
  `stock_to` int(11) DEFAULT NULL,
  `price_from` decimal(15,4) DEFAULT NULL,
  `price_to` decimal(15,4) DEFAULT NULL,
  `used_price_from` decimal(15,4) DEFAULT NULL,
  `used_price_to` decimal(15,4) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `stock_sync_items_stock_sync_run_id_foreign` (`stock_sync_run_id`),
  KEY `stock_sync_items_catalogue_product_id_foreign` (`catalogue_product_id`),
  KEY `stock_sync_items_used_variant_id_foreign` (`used_variant_id`),
  KEY `stock_sync_items_supplier_key` (`stock_sync_supplier_id`,`match_key`),
  KEY `stock_sync_items_variant` (`catalogue_product_variant_id`),
  CONSTRAINT `stock_sync_items_catalogue_product_id_foreign` FOREIGN KEY (`catalogue_product_id`) REFERENCES `catalogue_products` (`id`) ON DELETE SET NULL,
  CONSTRAINT `stock_sync_items_catalogue_product_variant_id_foreign` FOREIGN KEY (`catalogue_product_variant_id`) REFERENCES `catalogue_product_variants` (`id`) ON DELETE SET NULL,
  CONSTRAINT `stock_sync_items_stock_sync_run_id_foreign` FOREIGN KEY (`stock_sync_run_id`) REFERENCES `stock_sync_runs` (`id`) ON DELETE CASCADE,
  CONSTRAINT `stock_sync_items_stock_sync_supplier_id_foreign` FOREIGN KEY (`stock_sync_supplier_id`) REFERENCES `stock_sync_suppliers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `stock_sync_items_used_variant_id_foreign` FOREIGN KEY (`used_variant_id`) REFERENCES `catalogue_product_variants` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `stock_sync_runs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_sync_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `stock_sync_supplier_id` bigint(20) unsigned NOT NULL,
  `mode` varchar(16) NOT NULL DEFAULT 'preview',
  `source_type` varchar(16) NOT NULL DEFAULT 'upload',
  `file_name` varchar(255) NOT NULL DEFAULT '',
  `status` varchar(16) NOT NULL DEFAULT 'running',
  `rows_total` int(10) unsigned NOT NULL DEFAULT 0,
  `rows_valid` int(10) unsigned NOT NULL DEFAULT 0,
  `rows_matched` int(10) unsigned NOT NULL DEFAULT 0,
  `rows_unmatched` int(10) unsigned NOT NULL DEFAULT 0,
  `rows_ambiguous` int(10) unsigned NOT NULL DEFAULT 0,
  `skus_stock` int(10) unsigned NOT NULL DEFAULT 0,
  `skus_price` int(10) unsigned NOT NULL DEFAULT 0,
  `skus_used` int(10) unsigned NOT NULL DEFAULT 0,
  `skus_zeroed` int(10) unsigned NOT NULL DEFAULT 0,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `error` text DEFAULT NULL,
  `started_at` datetime NOT NULL,
  `finished_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `stock_sync_runs_user_id_foreign` (`user_id`),
  KEY `stock_sync_runs_stock_sync_supplier_id_started_at_index` (`stock_sync_supplier_id`,`started_at`),
  CONSTRAINT `stock_sync_runs_stock_sync_supplier_id_foreign` FOREIGN KEY (`stock_sync_supplier_id`) REFERENCES `stock_sync_suppliers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `stock_sync_runs_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `stock_sync_supplier_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_sync_supplier_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `profile_code` varchar(64) NOT NULL,
  `type` varchar(16) NOT NULL,
  `occurred_at` timestamp NOT NULL,
  `note` text NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `stock_sync_supplier_events_actor_id_foreign` (`actor_id`),
  KEY `stock_sync_supplier_events_occurred_at_index` (`occurred_at`),
  CONSTRAINT `stock_sync_supplier_events_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `stock_sync_suppliers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_sync_suppliers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(32) NOT NULL,
  `name` varchar(255) NOT NULL DEFAULT '',
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `sort` int(10) unsigned NOT NULL DEFAULT 0,
  `source_type` varchar(16) NOT NULL DEFAULT 'upload',
  `source_path` varchar(255) NOT NULL DEFAULT '',
  `source_url` varchar(255) NOT NULL DEFAULT '',
  `media_url` varchar(255) NOT NULL DEFAULT '',
  `auth_type` varchar(16) NOT NULL DEFAULT 'none',
  `auth_login` varchar(255) NOT NULL DEFAULT '',
  `auth_password` text DEFAULT NULL,
  `auth_url` varchar(255) NOT NULL DEFAULT '',
  `auth_extra` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`auth_extra`)),
  `sheet_index` int(10) unsigned NOT NULL DEFAULT 0,
  `skip_rows` int(10) unsigned NOT NULL DEFAULT 0,
  `column_map` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`column_map`)),
  `brands` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`brands`)),
  `variant_rules` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`variant_rules`)),
  `price_multiplier` decimal(15,6) NOT NULL DEFAULT 1.000000,
  `price_round` int(10) unsigned NOT NULL DEFAULT 0,
  `default_quantity` int(10) unsigned NOT NULL DEFAULT 0,
  `update_price` tinyint(1) NOT NULL DEFAULT 1,
  `update_stock` tinyint(1) NOT NULL DEFAULT 1,
  `zero_missing` tinyint(1) NOT NULL DEFAULT 1,
  `used_update` tinyint(1) NOT NULL DEFAULT 1,
  `used_multiplier` decimal(15,6) NOT NULL DEFAULT 0.700000,
  `used_round` int(10) unsigned NOT NULL DEFAULT 100,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `stock_sync_suppliers_code_unique` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `suppliers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `suppliers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) NOT NULL,
  `name` varchar(255) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `legacy_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suppliers_code_unique` (`code`),
  UNIQUE KEY `suppliers_legacy_id_unique` (`legacy_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `role` varchar(16) DEFAULT NULL,
  `order_card_width` varchar(16) NOT NULL DEFAULT 'narrow',
  `order_card_blocks` varchar(128) NOT NULL DEFAULT 'order,client,items,deposit,delivery,events',
  `order_item_columns` varchar(64) NOT NULL DEFAULT 'name,quantity,price,sum,term,weekend,prepay,deposit',
  `remember_token` varchar(100) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `board_notes_open` tinyint(1) NOT NULL DEFAULT 0,
  `orders_list_width` smallint(5) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_email_unique` (`email`),
  KEY `users_role_foreign` (`role`),
  CONSTRAINT `users_role_foreign` FOREIGN KEY (`role`) REFERENCES `roles` (`code`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;

/*M!999999\- enable the sandbox mode */ 

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `migrations` DISABLE KEYS */;
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (1,'0001_01_01_000000_create_users_table',1),
(2,'0001_01_01_000001_create_cache_table',1),
(3,'0001_01_01_000002_create_jobs_table',1),
(4,'2026_09_22_000001_create_locations_table',1),
(5,'2026_09_22_000002_create_rental_categories_table',1),
(6,'2026_09_22_000003_create_rental_category_translations_table',1),
(7,'2026_09_22_000004_create_rental_products_table',1),
(8,'2026_09_22_000005_create_rental_product_translations_table',1),
(9,'2026_09_22_000006_create_rental_settings_table',1),
(10,'2026_09_22_000007_create_rental_tariffs_table',1),
(11,'2026_09_22_000008_create_rental_tariff_tiers_table',1),
(12,'2026_09_22_000009_create_fleet_units_table',1),
(13,'2026_09_22_000010_create_fleet_unit_events_table',1),
(14,'2026_09_22_000011_create_rental_bookings_table',1),
(15,'2026_09_22_000012_create_rental_booking_events_table',1),
(16,'2026_09_22_000013_create_occupancies_table',1),
(17,'2026_09_23_000001_add_extra_info_to_rental_product_translations_table',1),
(18,'2026_09_23_000002_fix_rental_catalogue_column_types',1),
(19,'2026_09_23_000003_add_prices_to_rental_products_table',1),
(20,'2026_09_24_000001_create_rental_category_product_table',1),
(21,'2026_09_24_000002_add_is_staff_to_users_table',1),
(22,'2026_09_24_000003_remove_condition_from_rental_products_table',1),
(23,'2026_09_24_000004_rename_rental_catalogue_tables_to_catalogue',1),
(24,'2026_09_25_000001_create_suppliers_table',1),
(25,'2026_09_25_000002_create_catalogue_product_variants_table',1),
(26,'2026_09_25_000003_create_catalogue_variant_translations_table',1),
(27,'2026_09_25_000004_create_catalogue_variant_stocks_table',1),
(28,'2026_09_25_000005_create_catalogue_variant_supplier_stocks_table',1),
(29,'2026_09_25_000006_add_unique_index_to_suppliers_legacy_id',1),
(30,'2026_09_25_000007_drop_price_used_price_article_from_catalogue_products',1),
(31,'2026_09_25_000008_create_catalogue_images_table',1),
(32,'2026_09_25_000009_create_catalogue_variant_image_table',1),
(33,'2026_09_25_000010_add_source_to_catalogue_images_table',1),
(34,'2026_09_26_000001_drop_store_product_id_from_catalogue_products',1),
(35,'2026_09_26_000002_cascade_rental_tariffs_catalogue_product_id',1),
(36,'2026_09_27_000001_restrict_catalogue_categories_parent_id',1),
(37,'2026_09_27_000002_create_catalogue_product_types_table',1),
(38,'2026_09_27_000003_create_catalogue_product_type_translations_table',1),
(39,'2026_09_27_000004_add_catalogue_product_type_id_to_catalogue_products_table',1),
(40,'2026_09_27_000005_create_catalogue_attributes_table',1),
(41,'2026_09_27_000006_create_catalogue_attribute_translations_table',1),
(42,'2026_09_27_000007_create_catalogue_type_attribute_table',1),
(43,'2026_09_27_000008_create_catalogue_attribute_value_options_table',1),
(44,'2026_09_27_000009_create_catalogue_attribute_value_option_translations_table',1),
(45,'2026_09_27_000010_create_catalogue_attribute_values_table',1),
(46,'2026_09_27_000011_add_slug_to_catalogue_categories_table',1),
(47,'2026_09_27_000012_shrink_catalogue_translations_locale_columns',1),
(48,'2026_09_27_000013_shrink_short_domain_string_columns',1),
(49,'2026_09_27_000014_make_catalogue_category_product_key_composite',1),
(50,'2026_09_27_000015_make_catalogue_variant_image_key_composite',1),
(51,'2026_09_27_000016_add_video_url_to_catalogue_products_table',1),
(52,'2026_09_28_000001_add_main_variant_id_to_catalogue_products_table',1),
(53,'2026_10_01_000001_create_deposits_table',1),
(54,'2026_10_01_000002_split_status_into_two_axes_on_catalogue_products_table',1),
(55,'2026_10_01_000003_create_orders_table',1),
(56,'2026_10_01_000004_create_order_items_table',1),
(57,'2026_10_01_000005_create_order_events_table',1),
(58,'2026_10_01_000006_create_catalogue_image_removals_table',1),
(59,'2026_10_01_000007_create_catalogue_category_images_table',1),
(60,'2026_10_01_000008_add_source_to_catalogue_image_removals_table',1),
(61,'2026_10_01_000009_create_clients_table',1),
(62,'2026_10_01_000010_create_client_legacy_links_table',1),
(63,'2026_10_01_000011_make_rental_bookings_deposit_amount_nullable',1),
(64,'2026_10_02_000001_make_order_catalogue_keys_nullable',1),
(65,'2026_10_02_000002_add_delivery_to_orders',1),
(66,'2026_10_02_000003_add_role_to_users_table',1),
(67,'2026_10_02_000004_add_forward_foreign_keys',1),
(68,'2026_10_02_000005_extend_order_events',1),
(69,'2026_10_03_000001_clear_legacy_import_note',1),
(70,'2026_10_03_000002_add_email_to_clients_table',1),
(71,'2026_10_04_000001_create_catalogue_tags_table',1),
(72,'2026_10_04_000002_create_catalogue_tag_translations_table',1),
(73,'2026_10_04_000003_create_catalogue_product_tag_table',1),
(74,'2026_10_04_000004_widen_product_translation_seo_description',1),
(75,'2026_10_04_000005_create_order_status_labels_table',1),
(76,'2026_10_04_000006_add_listing_flags_to_catalogue_categories_table',1),
(77,'2026_10_04_000007_add_seo_keywords_to_catalogue_category_translations_table',1),
(78,'2026_10_04_000008_create_catalogue_category_filter_table',1),
(79,'2026_10_04_000009_create_rental_shop_settings_table',1),
(80,'2026_10_04_000010_add_number_to_orders_table',1),
(81,'2026_10_04_000011_make_order_number_nullable',1),
(82,'2026_10_04_000012_make_fleet_unit_size_nullable',1),
(83,'2026_10_04_000013_add_unit_tracking_to_catalogue_products',1),
(84,'2026_10_04_000014_drop_max_quantity_from_catalogue_products',1),
(85,'2026_10_04_000015_make_fleet_unit_acquired_at_nullable',1),
(86,'2026_10_04_000016_move_shop_setting_name_to_translations',1),
(87,'2026_10_04_000017_add_short_name_to_catalogue_products',1),
(88,'2026_10_04_000018_create_board_groups',1),
(89,'2026_10_04_000019_add_board_sort_to_catalogue_products',1),
(90,'2026_10_04_000020_widen_category_translation_seo_description',1),
(91,'2026_10_08_000001_add_deposit_rule_to_rental_shop_settings',1),
(92,'2026_10_08_000002_add_deposit_snapshot_to_orders',1),
(93,'2026_10_08_000003_drop_deposit_base_from_rental_shop_settings',1),
(94,'2026_10_08_000004_add_order_card_width_to_users',1),
(95,'2026_10_08_000005_add_order_card_blocks_to_users',1),
(96,'2026_10_09_000001_add_board_notes_open_to_users',1),
(97,'2026_10_09_000002_create_board_marks_table',1),
(98,'2026_10_09_000003_add_force_majeure_to_rental',1),
(99,'2026_10_10_000001_create_rental_booking_price_changes',1),
(100,'2026_10_10_000002_create_rental_lost_demand',1),
(101,'2026_10_11_000001_make_order_channel_nullable',1),
(102,'2026_10_12_000001_create_roles_and_role_powers',1),
(103,'2026_10_12_000002_add_orders_list_width_to_users',1),
(104,'2026_10_12_000003_drop_is_staff_from_users',1),
(105,'2026_10_12_000004_create_dev_login_links',1),
(106,'2026_10_13_000001_create_access_events_table',1),
(107,'2026_10_13_000002_create_rental_shop_setting_events_table',1),
(108,'2026_10_14_000001_create_client_events_table',1),
(109,'2026_10_14_000002_create_catalogue_events_table',1),
(110,'2026_10_14_000003_add_order_item_columns_to_users',1),
(111,'2026_10_14_000004_add_term_display_to_rental_shop_settings',1),
(112,'2026_10_14_000005_add_list_grid_to_rental_shop_settings',1),
(113,'2026_10_14_000006_add_term_tones_to_rental_shop_settings',1),
(114,'2026_10_16_000001_add_order_items_layout_to_users',1),
(115,'2026_10_16_000002_widen_order_card_blocks_on_users',1),
(116,'2026_10_16_000003_drop_order_items_layout_from_users',1),
(117,'2026_10_17_000001_create_static_pages_tables',1),
(118,'2026_10_17_000002_create_catalogue_collections_tables',1),
(119,'2026_10_17_000003_rename_two_product_slugs_to_the_snapshot',1),
(120,'2026_10_17_000010_create_blog_tables',1),
(121,'2026_10_17_000011_create_blog_post_params_table',1),
(122,'2026_10_18_000001_add_tree_order_to_catalogue_categories',1),
(123,'2026_10_18_000002_make_lost_demand_actor_nullable',1),
(124,'2026_10_18_000003_create_nova_poshta_directory',1),
(125,'2026_10_18_000004_add_description_to_static_page_translations',1),
(126,'2026_10_18_000005_add_second_name_to_nova_poshta_directory',1),
(127,'2026_10_18_000006_add_second_address_to_nova_poshta_branches',1),
(128,'2026_10_18_000007_add_missed_pages_to_nova_poshta_loads',1),
(129,'2026_10_19_000001_add_directory_keys_to_orders_delivery',1),
(130,'2026_10_19_000002_add_locale_to_orders',1),
(131,'2026_10_19_000003_create_order_notices_table',1),
(132,'2026_10_20_000001_drop_unread_columns_from_rental_settings',1),
(133,'2026_10_20_000002_drop_the_weekend_columns_from_rental_settings',1),
(134,'2026_10_20_000003_add_weekend_enabled_to_rental_shop_settings',1),
(135,'2026_10_21_000001_add_price_table_order_to_catalogue_categories',1),
(136,'2026_10_22_000001_create_customer_accounts_tables',1),
(137,'2026_10_22_000002_add_placed_by_account_to_orders',1),
(138,'2026_10_22_000003_create_account_claims_table',1),
(139,'2026_10_22_000004_create_account_claim_attempts_table',1),
(140,'2026_10_22_000005_add_manager_decision_to_account_claims',1),
(141,'2026_10_23_000001_create_account_claim_reopenings',1),
(142,'2026_10_24_000001_let_order_notices_hold_account_letters',1),
(143,'2026_10_24_000002_add_item_name_to_catalogue_product_translations',1),
(144,'2026_10_24_000003_create_order_number_lock',1),
(145,'2026_10_26_000001_add_stock_to_catalogue_product_variants',1),
(146,'2026_10_26_000002_create_stock_sync_suppliers',1),
(147,'2026_10_26_000003_create_stock_sync_runs',1),
(148,'2026_10_26_000004_create_stock_sync_items',1),
(149,'2026_10_27_000001_add_the_change_to_stock_sync_items',1),
(150,'2026_10_27_000002_create_stock_sync_supplier_events_table',1),
(151,'2026_10_28_000001_add_size_to_order_items',1),
(152,'2026_10_28_000002_add_variant_to_fleet_units',1),
(153,'2026_10_28_000003_drop_size_from_order_items',1),
(154,'2026_10_28_000004_add_variant_role_to_order_items',1),
(155,'2026_10_28_000005_drop_size_from_fleet_units',1),
(156,'2026_10_29_000001_add_brand_mark_to_rental_shop_settings',1),
(157,'2026_10_29_000002_add_ownership_and_events_to_static_pages',1),
(158,'2026_10_29_000003_add_header_terms_to_rental_shop_setting_translations',1),
(159,'2026_11_02_000001_add_the_info_strip_flag_to_static_pages',1),
(160,'2026_11_04_000001_add_short_name_to_catalogue_category_translations',1),
(161,'2026_11_05_000001_add_featured_image_to_blog_posts',1),
(162,'2026_11_07_000001_add_icon_to_catalogue_categories',1),
(163,'2026_11_08_000001_add_ours_since_to_blog_posts',1),
(164,'2026_11_08_000002_add_icon_image_to_catalogue_categories',1);
/*!40000 ALTER TABLE `migrations` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `board_marks` DISABLE KEYS */;
INSERT INTO `board_marks` (`id`, `code`, `mark`, `name_uk`, `name_ru`, `created_at`, `updated_at`) VALUES (1,'start','З','видано (перший день броні)','выдано (первый день брони)','2026-11-08 13:04:04','2026-11-08 13:04:04'),
(2,'end','С','здано (останній день броні)','сдано (последний день брони)','2026-11-08 13:04:04','2026-11-08 13:04:04'),
(3,'verbal','УБ','усна бронь','устная бронь','2026-11-08 13:04:04','2026-11-08 13:04:04'),
(4,'pinned','П','річ закріплено за бронню, але ще не видано (пунктирна рамка)','вещь закреплена за бронью, но ещё не выдана (пунктирная рамка)','2026-11-08 13:04:04','2026-11-08 13:04:04');
/*!40000 ALTER TABLE `board_marks` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `order_number_lock` DISABLE KEYS */;
INSERT INTO `order_number_lock` (`id`) VALUES (1);
/*!40000 ALTER TABLE `order_number_lock` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `roles` DISABLE KEYS */;
INSERT INTO `roles` (`code`, `name`, `is_builtin`, `created_at`, `updated_at`) VALUES ('catalogue_only','Лише каталог',0,'2026-11-08 13:04:04','2026-11-08 13:04:04'),
('full_access','Повний доступ',1,'2026-11-08 13:04:04','2026-11-08 13:04:04');
/*!40000 ALTER TABLE `roles` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `role_powers` DISABLE KEYS */;
INSERT INTO `role_powers` (`role`, `power`) VALUES ('catalogue_only','catalogue');
/*!40000 ALTER TABLE `role_powers` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `rental_shop_setting_translations` DISABLE KEYS */;
INSERT INTO `rental_shop_setting_translations` (`id`, `rental_shop_setting_id`, `locale`, `name`, `created_at`, `updated_at`, `terms_delivery`, `terms_payment`) VALUES (1,1,'ru','Туристический прокат Mandrivnyk','2026-11-08 13:04:04','2026-11-08 13:04:04','Доставка Новой Почтой','Оплата только за дни проката'),
(2,1,'uk',NULL,'2026-11-08 13:04:04','2026-11-08 13:04:04','Доставка Новою Поштою','Оплата тільки за дні прокату');
/*!40000 ALTER TABLE `rental_shop_setting_translations` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `order_status_labels` DISABLE KEYS */;
INSERT INTO `order_status_labels` (`id`, `code`, `name_uk`, `name_ru`, `color`, `icon`, `sort_order`, `created_at`, `updated_at`) VALUES (1,'request','Заявка','Заявка','gray',NULL,1,'2026-11-08 13:04:04','2026-11-08 13:04:04'),
(2,'processing','У роботі','В работе','gray',NULL,2,'2026-11-08 13:04:04','2026-11-08 13:04:04'),
(3,'verbal','Підтверджено по телефону','Подтверждено по телефону','gray',NULL,3,'2026-11-08 13:04:04','2026-11-08 13:04:04'),
(4,'paid','Оплачена бронь','Оплаченная бронь','gray',NULL,4,'2026-11-08 13:04:04','2026-11-08 13:04:04'),
(5,'issued','Видано','Выдано','gray',NULL,5,'2026-11-08 13:04:04','2026-11-08 13:04:04'),
(6,'shipped','Відправлено','Отправлено','gray',NULL,6,'2026-11-08 13:04:04','2026-11-08 13:04:04'),
(7,'returned','Здано','Сдано','gray',NULL,7,'2026-11-08 13:04:04','2026-11-08 13:04:04');
/*!40000 ALTER TABLE `order_status_labels` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `rental_shop_settings` DISABLE KEYS */;
INSERT INTO `rental_shop_settings` (`id`, `phone`, `sender_email`, `hours_mode`, `hours_days`, `hours_from`, `hours_to`, `order_number_format`, `created_at`, `updated_at`, `deposit_document_percent`, `deposit_documents`, `deposit_forms`, `term_format`, `term_days_place`, `list_grid`, `term_tones`, `term_repeat`, `weekend_enabled`, `brand_mark`) VALUES (1,'тел. 093 662 49 36','shop@mandrivnyk.kiev.ua','days','[1,2,3,4,5]','10:00','19:00','#100{$order.id}','2026-11-08 13:04:04','2026-11-08 13:04:04',50,'[\"Водійські права\",\"Закордонний паспорт (біометричний)\"]','[\"Готівка\",\"Переказ на рахунок\"]','year_once','under','rows',1,'each',1,'/images/mandrivnyk-mark.png');
/*!40000 ALTER TABLE `rental_shop_settings` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;

