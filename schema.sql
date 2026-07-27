-- Deal Scraper and Price Tracking System Database Schema
-- MySQL/MariaDB compatible

-- Configuration table for key-value settings
CREATE TABLE IF NOT EXISTS `config` (
    `key_name` VARCHAR(100) PRIMARY KEY,
    `value` TEXT,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Items table: stores unique products
CREATE TABLE IF NOT EXISTS `items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `asin` VARCHAR(50) NOT NULL UNIQUE,
    `title` VARCHAR(500) NOT NULL,
    `url` VARCHAR(1000) NOT NULL,
    `category` VARCHAR(100) DEFAULT 'electronics',
    `added_from` ENUM('deals_page', 'wishlist') DEFAULT 'deals_page',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_asin` (`asin`),
    INDEX `idx_category` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Price snapshots: every successful scrape records a price point
CREATE TABLE IF NOT EXISTS `price_snapshots` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `item_id` INT NOT NULL,
    `current_price` DECIMAL(10,2) NOT NULL,
    `original_price` DECIMAL(10,2) NOT NULL,
    `was_price` DECIMAL(10,2) NULL,
    `list_price` DECIMAL(10,2) NULL,
    `discount_percent` DECIMAL(5,2) NOT NULL,
    `is_prime` BOOLEAN DEFAULT FALSE,
    `sold_by` VARCHAR(255) NULL,
    `source` ENUM('historical_avg', 'keepa', 'was', 'list') NOT NULL,
    `scraped_at` DATETIME NOT NULL,
    FOREIGN KEY (`item_id`) REFERENCES `items`(`id`) ON DELETE CASCADE,
    INDEX `idx_item_id` (`item_id`),
    INDEX `idx_scraped_at` (`scraped_at`),
    INDEX `idx_discount` (`discount_percent`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Email log: tracks which deals have been emailed
CREATE TABLE IF NOT EXISTS `email_log` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `item_id` INT NOT NULL,
    `price_snapshot_id` INT NOT NULL,
    `sent_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`item_id`) REFERENCES `items`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`price_snapshot_id`) REFERENCES `price_snapshots`(`id`) ON DELETE CASCADE,
    INDEX `idx_sent_at` (`sent_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Wishlist: manually added product URLs to track
CREATE TABLE IF NOT EXISTS `wishlist` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `url` VARCHAR(1000) NOT NULL,
    `asin` VARCHAR(50) NOT NULL,
    `added_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_asin` (`asin`),
    INDEX `idx_asin` (`asin`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Insert default configuration values
INSERT INTO `config` (`key_name`, `value`) VALUES
    ('db_version', '1.0'),
    ('last_email_sent', '0'),
    ('last_scraper_run', '0')
ON DUPLICATE KEY UPDATE `value` = `value`;
