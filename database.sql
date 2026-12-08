-- =========================================================
-- MEDAN UMKM CONNECT - DATABASE UTAMA
-- Marketplace multi-penjual | Instalasi baru / database kosong
-- Backup database lama sebelum menjalankan skrip ini.
-- =========================================================

CREATE DATABASE IF NOT EXISTS medan_umkm_connect CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE medan_umkm_connect;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS complaint_replies;
DROP TABLE IF EXISTS complaints;
DROP TABLE IF EXISTS notifications;
DROP TABLE IF EXISTS messages;
DROP TABLE IF EXISTS reviews;
DROP TABLE IF EXISTS transactions;
DROP TABLE IF EXISTS order_items;
DROP TABLE IF EXISTS seller_orders;
DROP TABLE IF EXISTS orders;
DROP TABLE IF EXISTS cart_items;
DROP TABLE IF EXISTS favorites;
DROP TABLE IF EXISTS products;
DROP TABLE IF EXISTS sellers;
DROP TABLE IF EXISTS users;
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE users (
 id INT AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(120) NOT NULL,
 email VARCHAR(255) NULL UNIQUE,
 phone VARCHAR(30) NULL,
 password VARCHAR(255) NOT NULL,
 role ENUM('buyer','seller','admin') NOT NULL DEFAULT 'buyer',
 district VARCHAR(100) NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_users_role (role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sellers (
 id INT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NULL,
 business_name VARCHAR(160) NOT NULL,
 category VARCHAR(100) NULL,
 ownership_status VARCHAR(80) NULL,
 nib_status ENUM('has_nib','no_nib') NULL,
 nib_number VARCHAR(40) NULL,
 city VARCHAR(100) NOT NULL DEFAULT 'Medan',
 district VARCHAR(100) NULL,
 kelurahan VARCHAR(100) NULL,
 address TEXT NULL,
 latitude DECIMAL(10,7) NULL,
 longitude DECIMAL(10,7) NULL,
 whatsapp VARCHAR(30) NULL,
 business_photo VARCHAR(255) NULL,
 product_photo VARCHAR(255) NULL,
 status ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
 is_featured TINYINT(1) NOT NULL DEFAULT 0,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_seller_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL,
 INDEX idx_sellers_status(status), INDEX idx_sellers_city(city), INDEX idx_sellers_user(user_id),
 INDEX idx_sellers_coordinates(latitude, longitude)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE products (
 id INT AUTO_INCREMENT PRIMARY KEY,
 seller_id INT NOT NULL,
 name VARCHAR(180) NOT NULL,
 category VARCHAR(80) NOT NULL,
 description TEXT NULL,
 price DECIMAL(12,2) NOT NULL,
 old_price DECIMAL(12,2) NULL,
 image VARCHAR(255) NULL,
 badge VARCHAR(50) NULL,
 rating DECIMAL(2,1) NOT NULL DEFAULT 5.0,
 review_count INT NOT NULL DEFAULT 0,
 is_featured TINYINT(1) NOT NULL DEFAULT 0,
 status ENUM('pending','active','rejected') NOT NULL DEFAULT 'pending',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_product_seller FOREIGN KEY(seller_id) REFERENCES sellers(id) ON DELETE CASCADE,
 INDEX idx_product_category(category), INDEX idx_product_status(status),
 INDEX idx_product_seller(seller_id), INDEX idx_product_featured(is_featured)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE favorites (
 id INT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL,
 product_id INT NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_favorite(user_id,product_id),
 CONSTRAINT fk_favorite_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
 CONSTRAINT fk_favorite_product FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE CASCADE,
 INDEX idx_favorites_product(product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cart_items (
 id INT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL,
 product_id INT NOT NULL,
 quantity INT NOT NULL DEFAULT 1,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_cart(user_id,product_id),
 CONSTRAINT fk_cart_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
 CONSTRAINT fk_cart_product FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE CASCADE,
 INDEX idx_cart_product(product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Satu checkout pembeli dapat memiliki beberapa seller_orders.
CREATE TABLE orders (
 id INT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL,
 order_number VARCHAR(50) NOT NULL UNIQUE,
 total_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
 shipping_address TEXT NOT NULL,
 recipient_name VARCHAR(120) NOT NULL,
 recipient_phone VARCHAR(30) NOT NULL,
 status ENUM('pending','confirmed','processing','shipped','completed','cancelled') NOT NULL DEFAULT 'pending',
 payment_status ENUM('unpaid','pending','paid','failed','refunded') NOT NULL DEFAULT 'unpaid',
 notes TEXT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_orders_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE RESTRICT,
 INDEX idx_orders_user(user_id), INDEX idx_orders_status(status),
 INDEX idx_orders_payment_status(payment_status), INDEX idx_orders_created(created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE seller_orders (
 id INT AUTO_INCREMENT PRIMARY KEY,
 order_id INT NOT NULL,
 seller_id INT NULL,
 seller_name VARCHAR(160) NOT NULL,
 subtotal DECIMAL(14,2) NOT NULL DEFAULT 0,
 shipping_cost DECIMAL(14,2) NOT NULL DEFAULT 0,
 status ENUM('pending','confirmed','processing','shipped','delivered','completed','cancelled') NOT NULL DEFAULT 'pending',
 tracking_number VARCHAR(100) NULL,
 notes TEXT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_seller_orders_order FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE RESTRICT,
 CONSTRAINT fk_seller_orders_seller FOREIGN KEY(seller_id) REFERENCES sellers(id) ON DELETE SET NULL,
 INDEX idx_seller_orders_order(order_id), INDEX idx_seller_orders_seller(seller_id),
 INDEX idx_seller_orders_status(status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_items (
 id INT AUTO_INCREMENT PRIMARY KEY,
 seller_order_id INT NOT NULL,
 product_id INT NULL,
 product_name VARCHAR(180) NOT NULL,
 product_image VARCHAR(255) NULL,
 price DECIMAL(14,2) NOT NULL,
 quantity INT NOT NULL,
 subtotal DECIMAL(14,2) NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_order_items_seller_order FOREIGN KEY(seller_order_id) REFERENCES seller_orders(id) ON DELETE RESTRICT,
 CONSTRAINT fk_order_items_product FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE SET NULL,
 INDEX idx_order_items_seller_order(seller_order_id), INDEX idx_order_items_product(product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE transactions (
 id INT AUTO_INCREMENT PRIMARY KEY,
 order_id INT NOT NULL,
 transaction_code VARCHAR(80) NOT NULL UNIQUE,
 payment_method VARCHAR(60) NULL,
 amount DECIMAL(14,2) NOT NULL,
 payment_status ENUM('pending','paid','failed','expired','refunded') NOT NULL DEFAULT 'pending',
 provider_reference VARCHAR(150) NULL,
 paid_at DATETIME NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_transactions_order FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE RESTRICT,
 INDEX idx_transactions_order(order_id), INDEX idx_transactions_status(payment_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reviews (
 id INT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL,
 product_id INT NOT NULL,
 order_item_id INT NULL,
 rating TINYINT NOT NULL,
 review_text TEXT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_review_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
 CONSTRAINT fk_review_product FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE CASCADE,
 CONSTRAINT fk_review_order_item FOREIGN KEY(order_item_id) REFERENCES order_items(id) ON DELETE SET NULL,
 UNIQUE KEY uq_review_order_item(order_item_id),
 INDEX idx_reviews_product(product_id), INDEX idx_reviews_user(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE messages (
 id INT AUTO_INCREMENT PRIMARY KEY,
 sender_id INT NOT NULL,
 receiver_id INT NOT NULL,
 message TEXT NOT NULL,
 is_read TINYINT(1) NOT NULL DEFAULT 0,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_message_sender FOREIGN KEY(sender_id) REFERENCES users(id) ON DELETE CASCADE,
 CONSTRAINT fk_message_receiver FOREIGN KEY(receiver_id) REFERENCES users(id) ON DELETE CASCADE,
 INDEX idx_messages_sender_receiver(sender_id,receiver_id),
 INDEX idx_messages_receiver_read(receiver_id,is_read)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notifications (
 id INT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL,
 title VARCHAR(180) NOT NULL,
 message TEXT NOT NULL,
 link VARCHAR(255) NULL,
 is_read TINYINT(1) NOT NULL DEFAULT 0,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_notification_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
 INDEX idx_user_read(user_id,is_read), INDEX idx_notifications_created(created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE complaints (
 id INT AUTO_INCREMENT PRIMARY KEY,
 user_id INT NOT NULL,
 category VARCHAR(80) NOT NULL,
 subject VARCHAR(180) NOT NULL,
 description TEXT NOT NULL,
 status ENUM('pending','processing','resolved','rejected') NOT NULL DEFAULT 'pending',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_complaints_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
 INDEX idx_complaints_user(user_id), INDEX idx_complaints_status(status), INDEX idx_complaints_updated(updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE complaint_replies (
 id INT AUTO_INCREMENT PRIMARY KEY,
 complaint_id INT NOT NULL,
 sender_id INT NOT NULL,
 message TEXT NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_reply_complaint FOREIGN KEY(complaint_id) REFERENCES complaints(id) ON DELETE CASCADE,
 CONSTRAINT fk_reply_sender FOREIGN KEY(sender_id) REFERENCES users(id) ON DELETE CASCADE,
 INDEX idx_reply_complaint(complaint_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- DATA CONTOH
INSERT INTO users(name,email,phone,password,role) VALUES
('Administrator','admin@medanumkm.test','081234567890','Admin12345!','admin');

INSERT INTO sellers(business_name,city,whatsapp,status,is_featured) VALUES
('Bika Ambon Zulaikha','Medan','6281234567890','verified',1),
('Bolu Gulung Meranti','Medan','6281234567891','verified',1),
('Tenun Ulos Sianjur','Medan','6281234567892','verified',0),
('Kopi Toba Roastery','Medan','6281234567893','verified',0);

INSERT INTO products(seller_id,name,category,description,price,old_price,badge,rating,review_count,is_featured,status) VALUES
(1,'Bika Ambon Original Pandan Kotak','Kuliner Khas','Bika ambon pandan khas Medan.',65000,75000,'Promo 15%',4.9,1200,1,'active'),
(2,'Bolu Gulung Spesial Keju Standard','Kuliner Khas','Bolu gulung dengan isian keju.',90000,NULL,'Terlaris',4.9,2400,1,'active'),
(3,'Kain Tenun Ulos Sadum Asli Motif Benang Emas','Tenun Ulos & Kriya','Kain tenun ulos motif tradisional.',350000,420000,'Kriya Asli',4.8,340,1,'active'),
(4,'Kopi Arabika Sidikalang Single Origin 250gr','Kopi & Minuman','Kopi arabika pilihan dari Sidikalang.',55000,NULL,'Organik',5.0,870,1,'active');

-- Selesai. Password admin contoh harus diganti setelah instalasi.
-- Jalankan satu kali pada database medan_umkm_connect yang sudah digunakan.
-- Tidak menghapus tabel atau data yang sudah ada.
ALTER TABLE transactions
    ADD COLUMN proof_file VARCHAR(255) NULL AFTER provider_reference,
    ADD COLUMN proof_uploaded_at DATETIME NULL AFTER proof_file;
-- =========================================================
-- AKUN DEMO MEDAN UMKM CONNECT
-- Password disimpan sebagai teks biasa sesuai permintaan.
-- Hanya untuk pengujian lokal, jangan digunakan di produksi.
-- Database: medan_umkm_connect
-- =========================================================

USE medan_umkm_connect;

START TRANSACTION;

-- 1. Akun pembeli
INSERT INTO users (name, email, phone, password, role)
VALUES (
    'Andi Pratama',
    'pembeli@medanumkm.test',
    '081234567801',
    'Pembeli123!',
    'buyer'
)
ON DUPLICATE KEY UPDATE
    name = VALUES(name),
    phone = VALUES(phone),
    password = VALUES(password),
    role = 'buyer';

-- 2. Akun pelaku UMKM
INSERT INTO users (name, email, phone, password, role)
VALUES (
    'Siti Rahma',
    'umkm@medanumkm.test',
    '081234567802',
    'Umkm12345!',
    'seller'
)
ON DUPLICATE KEY UPDATE
    name = VALUES(name),
    phone = VALUES(phone),
    password = VALUES(password),
    role = 'seller';

-- Ambil ID akun UMKM
SET @seller_user_id = (
    SELECT id FROM users WHERE email = 'umkm@medanumkm.test' LIMIT 1
);

-- Perbarui profil UMKM jika sudah ada
UPDATE sellers
SET business_name = 'Kerajinan Ulos Medan',
    category = 'Tenun Ulos & Kriya',
    city = 'Medan',
    whatsapp = '081234567802',
    status = 'pending'
WHERE user_id = @seller_user_id;

-- Buat profil UMKM jika belum ada
INSERT INTO sellers (user_id, business_name, category, city, whatsapp, status)
SELECT @seller_user_id, 'Kerajinan Ulos Medan', 'Tenun Ulos & Kriya', 'Medan', '081234567802', 'pending'
WHERE @seller_user_id IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM sellers WHERE user_id = @seller_user_id
  );

COMMIT;

-- Tampilkan akun yang dibuat
SELECT id, name, email, phone, password, role
FROM users
WHERE email IN ('pembeli@medanumkm.test', 'umkm@medanumkm.test')
ORDER BY role;

SELECT id, user_id, business_name, city, whatsapp, status
FROM sellers
WHERE user_id = @seller_user_id;
-- Migrasi aman untuk menambahkan koordinat pada tabel sellers.
-- Tidak menghapus tabel, baris, atau data yang sudah ada.
-- Jalankan pada database medan_umkm_connect melalui phpMyAdmin > SQL.

SET @db_name = DATABASE();

SET @has_latitude = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'sellers' AND COLUMN_NAME = 'latitude'
);
SET @sql_latitude = IF(
    @has_latitude = 0,
    'ALTER TABLE sellers ADD COLUMN latitude DECIMAL(10,7) NULL AFTER address',
    'SELECT ''Kolom latitude sudah tersedia; tidak ada perubahan.'' AS info'
);
PREPARE stmt_latitude FROM @sql_latitude;
EXECUTE stmt_latitude;
DEALLOCATE PREPARE stmt_latitude;

SET @has_longitude = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'sellers' AND COLUMN_NAME = 'longitude'
);
SET @sql_longitude = IF(
    @has_longitude = 0,
    'ALTER TABLE sellers ADD COLUMN longitude DECIMAL(10,7) NULL AFTER latitude',
    'SELECT ''Kolom longitude sudah tersedia; tidak ada perubahan.'' AS info'
);
PREPARE stmt_longitude FROM @sql_longitude;
EXECUTE stmt_longitude;
DEALLOCATE PREPARE stmt_longitude;

SET @has_coordinate_index = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'sellers' AND INDEX_NAME = 'idx_sellers_coordinates'
);
SET @sql_coordinate_index = IF(
    @has_coordinate_index = 0,
    'ALTER TABLE sellers ADD INDEX idx_sellers_coordinates (latitude, longitude)',
    'SELECT ''Index koordinat sudah tersedia; tidak ada perubahan.'' AS info'
);
PREPARE stmt_coordinate_index FROM @sql_coordinate_index;
EXECUTE stmt_coordinate_index;
DEALLOCATE PREPARE stmt_coordinate_index;

SELECT 'Migrasi koordinat sellers selesai.' AS hasil;
-- Jalankan satu kali pada database medan_umkm_connect yang sudah ada.
-- Tidak menghapus atau mengubah tabel dan data lama.

CREATE TABLE IF NOT EXISTS seller_profile_visits (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    seller_id INT NOT NULL,
    visitor_hash CHAR(64) NOT NULL,
    visit_date DATE NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_seller_visitor_day (seller_id, visitor_hash, visit_date),
    KEY idx_seller_visit_date (seller_id, visit_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS seller_marketing_settings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    seller_id INT NOT NULL,
    offline_percentage TINYINT UNSIGNED NOT NULL DEFAULT 65,
    monthly_budget INT UNSIGNED NOT NULL DEFAULT 500000,
    target_customers TEXT NULL,
    focus_product_id INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_marketing_seller (seller_id),
    KEY idx_marketing_focus_product (focus_product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Jalankan SATU KALI di phpMyAdmin pada database medan_umkm_connect.
-- Menambahkan waktu pesan diterima tanpa menghapus atau mengubah pesan lama.
ALTER TABLE messages
    ADD COLUMN delivered_at DATETIME NULL AFTER is_read,
    ADD INDEX idx_messages_delivery (receiver_id, delivered_at);
-- =========================================================
-- MEDAN UMKM CONNECT - MIGRASI FITUR KAMPANYE
-- Aman untuk database yang sudah berjalan: tidak DROP tabel/data.
-- Jalankan pada database medan_umkm_connect.
-- =========================================================
USE medan_umkm_connect;

CREATE TABLE IF NOT EXISTS campaigns (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(180) NOT NULL,
    description TEXT NULL,
    banner_image VARCHAR(255) NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    status ENUM('draft','scheduled','active','ended','cancelled') NOT NULL DEFAULT 'draft',
    created_by INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_campaign_status_dates (status, starts_at, ends_at),
    KEY idx_campaign_dates (starts_at, ends_at),
    CONSTRAINT fk_campaign_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campaign_products (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    campaign_id INT UNSIGNED NOT NULL,
    product_id INT NOT NULL,
    seller_id INT NOT NULL,
    discount_type ENUM('percentage','fixed') NOT NULL DEFAULT 'percentage',
    discount_value DECIMAL(12,2) NOT NULL,
    status ENUM('pending','approved','rejected','withdrawn') NOT NULL DEFAULT 'pending',
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    review_note VARCHAR(500) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_campaign_product (campaign_id, product_id),
    KEY idx_campaign_products_campaign_status (campaign_id, status),
    KEY idx_campaign_products_product_status (product_id, status),
    KEY idx_campaign_products_seller (seller_id, status),
    CONSTRAINT fk_cp_campaign FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    CONSTRAINT fk_cp_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
    CONSTRAINT fk_cp_seller FOREIGN KEY (seller_id) REFERENCES sellers(id) ON DELETE CASCADE,
    CONSTRAINT fk_cp_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Simpan harga normal, potongan, dan kampanye pada setiap baris pesanan.
-- Kolom dibuat satu per satu secara idempoten agar aman dijalankan ulang.
SET @db_name = DATABASE();

SET @has_original_price = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'original_price'
);
SET @sql_original_price = IF(
    @has_original_price = 0,
    'ALTER TABLE order_items ADD COLUMN original_price DECIMAL(14,2) NULL AFTER price',
    'SELECT ''order_items.original_price sudah tersedia'' AS info'
);
PREPARE stmt_original_price FROM @sql_original_price;
EXECUTE stmt_original_price;
DEALLOCATE PREPARE stmt_original_price;

SET @has_discount_amount = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'discount_amount'
);
SET @sql_discount_amount = IF(
    @has_discount_amount = 0,
    'ALTER TABLE order_items ADD COLUMN discount_amount DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER original_price',
    'SELECT ''order_items.discount_amount sudah tersedia'' AS info'
);
PREPARE stmt_discount_amount FROM @sql_discount_amount;
EXECUTE stmt_discount_amount;
DEALLOCATE PREPARE stmt_discount_amount;

SET @has_campaign_id = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'campaign_id'
);
SET @sql_campaign_id = IF(
    @has_campaign_id = 0,
    'ALTER TABLE order_items ADD COLUMN campaign_id INT UNSIGNED NULL AFTER discount_amount',
    'SELECT ''order_items.campaign_id sudah tersedia'' AS info'
);
PREPARE stmt_campaign_id FROM @sql_campaign_id;
EXECUTE stmt_campaign_id;
DEALLOCATE PREPARE stmt_campaign_id;

SET @has_campaign_index = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'order_items' AND INDEX_NAME = 'idx_order_items_campaign'
);
SET @sql_campaign_index = IF(
    @has_campaign_index = 0,
    'ALTER TABLE order_items ADD INDEX idx_order_items_campaign (campaign_id)',
    'SELECT ''Index kampanye order_items sudah tersedia'' AS info'
);
PREPARE stmt_campaign_index FROM @sql_campaign_index;
EXECUTE stmt_campaign_index;
DEALLOCATE PREPARE stmt_campaign_index;

-- Backfill catatan harga lama: harga lama dianggap harga normal.
UPDATE order_items
SET original_price = price
WHERE original_price IS NULL;

SELECT 'Migrasi fitur kampanye selesai. Tidak ada tabel atau data lama yang dihapus.' AS hasil;
-- =========================================================
-- MEDAN UMKM CONNECT - MIGRASI FITUR KAMPANYE
-- Aman untuk database yang sudah berjalan: tidak DROP tabel/data.
-- Jalankan pada database medan_umkm_connect.
-- =========================================================
USE medan_umkm_connect;

CREATE TABLE IF NOT EXISTS campaigns (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(180) NOT NULL,
    description TEXT NULL,
    banner_image VARCHAR(255) NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    status ENUM('draft','scheduled','active','ended','cancelled') NOT NULL DEFAULT 'draft',
    created_by INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_campaign_status_dates (status, starts_at, ends_at),
    KEY idx_campaign_dates (starts_at, ends_at),
    CONSTRAINT fk_campaign_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campaign_products (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    campaign_id INT UNSIGNED NOT NULL,
    product_id INT NOT NULL,
    seller_id INT NOT NULL,
    discount_type ENUM('percentage','fixed') NOT NULL DEFAULT 'percentage',
    discount_value DECIMAL(12,2) NOT NULL,
    status ENUM('pending','approved','rejected','withdrawn') NOT NULL DEFAULT 'pending',
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    review_note VARCHAR(500) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_campaign_product (campaign_id, product_id),
    KEY idx_campaign_products_campaign_status (campaign_id, status),
    KEY idx_campaign_products_product_status (product_id, status),
    KEY idx_campaign_products_seller (seller_id, status),
    CONSTRAINT fk_cp_campaign FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    CONSTRAINT fk_cp_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
    CONSTRAINT fk_cp_seller FOREIGN KEY (seller_id) REFERENCES sellers(id) ON DELETE CASCADE,
    CONSTRAINT fk_cp_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Simpan harga normal, potongan, dan kampanye pada setiap baris pesanan.
-- Kolom dibuat satu per satu secara idempoten agar aman dijalankan ulang.
SET @db_name = DATABASE();

SET @has_original_price = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'original_price'
);
SET @sql_original_price = IF(
    @has_original_price = 0,
    'ALTER TABLE order_items ADD COLUMN original_price DECIMAL(14,2) NULL AFTER price',
    'SELECT ''order_items.original_price sudah tersedia'' AS info'
);
PREPARE stmt_original_price FROM @sql_original_price;
EXECUTE stmt_original_price;
DEALLOCATE PREPARE stmt_original_price;

SET @has_discount_amount = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'discount_amount'
);
SET @sql_discount_amount = IF(
    @has_discount_amount = 0,
    'ALTER TABLE order_items ADD COLUMN discount_amount DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER original_price',
    'SELECT ''order_items.discount_amount sudah tersedia'' AS info'
);
PREPARE stmt_discount_amount FROM @sql_discount_amount;
EXECUTE stmt_discount_amount;
DEALLOCATE PREPARE stmt_discount_amount;

SET @has_campaign_id = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'campaign_id'
);
SET @sql_campaign_id = IF(
    @has_campaign_id = 0,
    'ALTER TABLE order_items ADD COLUMN campaign_id INT UNSIGNED NULL AFTER discount_amount',
    'SELECT ''order_items.campaign_id sudah tersedia'' AS info'
);
PREPARE stmt_campaign_id FROM @sql_campaign_id;
EXECUTE stmt_campaign_id;
DEALLOCATE PREPARE stmt_campaign_id;

SET @has_campaign_index = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'order_items' AND INDEX_NAME = 'idx_order_items_campaign'
);
SET @sql_campaign_index = IF(
    @has_campaign_index = 0,
    'ALTER TABLE order_items ADD INDEX idx_order_items_campaign (campaign_id)',
    'SELECT ''Index kampanye order_items sudah tersedia'' AS info'
);
PREPARE stmt_campaign_index FROM @sql_campaign_index;
EXECUTE stmt_campaign_index;
DEALLOCATE PREPARE stmt_campaign_index;

-- Backfill catatan harga lama: harga lama dianggap harga normal.
UPDATE order_items
SET original_price = price
WHERE original_price IS NULL;

SELECT 'Migrasi fitur kampanye selesai. Tidak ada tabel atau data lama yang dihapus.' AS hasil;
-- =========================================================
-- MEDAN UMKM CONNECT - MIGRASI FITUR KAMPANYE
-- Aman untuk database yang sudah berjalan: tidak DROP tabel/data.
-- Jalankan pada database medan_umkm_connect.
-- =========================================================
USE medan_umkm_connect;

CREATE TABLE IF NOT EXISTS campaigns (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(180) NOT NULL,
    description TEXT NULL,
    banner_image VARCHAR(255) NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    status ENUM('draft','scheduled','active','ended','cancelled') NOT NULL DEFAULT 'draft',
    created_by INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_campaign_status_dates (status, starts_at, ends_at),
    KEY idx_campaign_dates (starts_at, ends_at),
    CONSTRAINT fk_campaign_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campaign_products (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    campaign_id INT UNSIGNED NOT NULL,
    product_id INT NOT NULL,
    seller_id INT NOT NULL,
    discount_type ENUM('percentage','fixed') NOT NULL DEFAULT 'percentage',
    discount_value DECIMAL(12,2) NOT NULL,
    status ENUM('pending','approved','rejected','withdrawn') NOT NULL DEFAULT 'pending',
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    review_note VARCHAR(500) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_campaign_product (campaign_id, product_id),
    KEY idx_campaign_products_campaign_status (campaign_id, status),
    KEY idx_campaign_products_product_status (product_id, status),
    KEY idx_campaign_products_seller (seller_id, status),
    CONSTRAINT fk_cp_campaign FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    CONSTRAINT fk_cp_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
    CONSTRAINT fk_cp_seller FOREIGN KEY (seller_id) REFERENCES sellers(id) ON DELETE CASCADE,
    CONSTRAINT fk_cp_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Simpan harga normal, potongan, dan kampanye pada setiap baris pesanan.
-- Kolom dibuat satu per satu secara idempoten agar aman dijalankan ulang.
SET @db_name = DATABASE();

SET @has_original_price = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'original_price'
);
SET @sql_original_price = IF(
    @has_original_price = 0,
    'ALTER TABLE order_items ADD COLUMN original_price DECIMAL(14,2) NULL AFTER price',
    'SELECT ''order_items.original_price sudah tersedia'' AS info'
);
PREPARE stmt_original_price FROM @sql_original_price;
EXECUTE stmt_original_price;
DEALLOCATE PREPARE stmt_original_price;

SET @has_discount_amount = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'discount_amount'
);
SET @sql_discount_amount = IF(
    @has_discount_amount = 0,
    'ALTER TABLE order_items ADD COLUMN discount_amount DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER original_price',
    'SELECT ''order_items.discount_amount sudah tersedia'' AS info'
);
PREPARE stmt_discount_amount FROM @sql_discount_amount;
EXECUTE stmt_discount_amount;
DEALLOCATE PREPARE stmt_discount_amount;

SET @has_campaign_id = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'campaign_id'
);
SET @sql_campaign_id = IF(
    @has_campaign_id = 0,
    'ALTER TABLE order_items ADD COLUMN campaign_id INT UNSIGNED NULL AFTER discount_amount',
    'SELECT ''order_items.campaign_id sudah tersedia'' AS info'
);
PREPARE stmt_campaign_id FROM @sql_campaign_id;
EXECUTE stmt_campaign_id;
DEALLOCATE PREPARE stmt_campaign_id;

SET @has_campaign_index = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'order_items' AND INDEX_NAME = 'idx_order_items_campaign'
);
SET @sql_campaign_index = IF(
    @has_campaign_index = 0,
    'ALTER TABLE order_items ADD INDEX idx_order_items_campaign (campaign_id)',
    'SELECT ''Index kampanye order_items sudah tersedia'' AS info'
);
PREPARE stmt_campaign_index FROM @sql_campaign_index;
EXECUTE stmt_campaign_index;
DEALLOCATE PREPARE stmt_campaign_index;

-- Backfill catatan harga lama: harga lama dianggap harga normal.
UPDATE order_items
SET original_price = price
WHERE original_price IS NULL;

SELECT 'Migrasi fitur kampanye selesai. Tidak ada tabel atau data lama yang dihapus.' AS hasil;
-- Migrasi aman Rekomendasi Produk & Voucher Medan UMKM Connect
-- Jalankan pada database medan_umkm_connect. Tidak menghapus tabel/data.
USE medan_umkm_connect;

CREATE TABLE IF NOT EXISTS vouchers (
 id INT AUTO_INCREMENT PRIMARY KEY,
 code VARCHAR(30) NOT NULL UNIQUE,
 title VARCHAR(150) NOT NULL,
 discount_type ENUM('fixed','percentage') NOT NULL DEFAULT 'fixed',
 discount_value DECIMAL(12,2) NOT NULL,
 minimum_order DECIMAL(14,2) NOT NULL DEFAULT 0,
 quota INT UNSIGNED NOT NULL DEFAULT 1,
 starts_at DATETIME NOT NULL,
 ends_at DATETIME NOT NULL,
 status ENUM('active','inactive') NOT NULL DEFAULT 'active',
 created_by INT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_vouchers_creator FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE SET NULL,
 INDEX idx_vouchers_status_dates(status,starts_at,ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS voucher_claims (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 voucher_id INT NOT NULL,
 user_id INT NOT NULL,
 status ENUM('claimed','used','expired','cancelled') NOT NULL DEFAULT 'claimed',
 claimed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 used_at DATETIME NULL,
 order_id INT NULL,
 UNIQUE KEY uq_voucher_claim_user(voucher_id,user_id),
 INDEX idx_voucher_claim_status(voucher_id,status),
 INDEX idx_voucher_claim_user(user_id,status),
 CONSTRAINT fk_claim_voucher FOREIGN KEY(voucher_id) REFERENCES vouchers(id) ON DELETE CASCADE,
 CONSTRAINT fk_claim_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
 CONSTRAINT fk_claim_order FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @db_name = DATABASE();
SET @has_voucher_id = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='orders' AND COLUMN_NAME='voucher_id');
SET @sql_voucher_id = IF(@has_voucher_id=0,'ALTER TABLE orders ADD COLUMN voucher_id INT NULL AFTER total_amount','SELECT ''orders.voucher_id sudah tersedia'' AS info');
PREPARE stmt_voucher_id FROM @sql_voucher_id; EXECUTE stmt_voucher_id; DEALLOCATE PREPARE stmt_voucher_id;
SET @has_voucher_discount = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='orders' AND COLUMN_NAME='voucher_discount');
SET @sql_voucher_discount = IF(@has_voucher_discount=0,'ALTER TABLE orders ADD COLUMN voucher_discount DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER voucher_id','SELECT ''orders.voucher_discount sudah tersedia'' AS info');
PREPARE stmt_voucher_discount FROM @sql_voucher_discount; EXECUTE stmt_voucher_discount; DEALLOCATE PREPARE stmt_voucher_discount;
