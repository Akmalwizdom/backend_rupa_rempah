CREATE DATABASE IF NOT EXISTS rupa_rempah CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE rupa_rempah;

CREATE TABLE IF NOT EXISTS products (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  category VARCHAR(50) NOT NULL,
  description TEXT NOT NULL,
  price INT NOT NULL,
  image_path VARCHAR(255) NOT NULL DEFAULT '',
  accent BIGINT NOT NULL DEFAULT 4286274870,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(120) NOT NULL,
  username VARCHAR(60) NOT NULL UNIQUE,
  email VARCHAR(254) NULL,
  password_hash VARCHAR(255) NULL,
  provider VARCHAR(20) NOT NULL DEFAULT 'password',
  provider_uid VARCHAR(128) NULL,
  role ENUM('customer', 'admin') NOT NULL DEFAULT 'customer',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY users_provider_uid_unique (provider, provider_uid),
  KEY users_role_active_idx (role, is_active)
);

CREATE TABLE IF NOT EXISTS auth_tokens (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  expires_at DATETIME NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT auth_tokens_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  KEY auth_tokens_expiry_idx (expires_at)
);

CREATE TABLE IF NOT EXISTS sales (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id VARCHAR(50) NOT NULL UNIQUE,
  user_id BIGINT UNSIGNED NOT NULL,
  subtotal INT UNSIGNED NOT NULL,
  shipping_cost INT UNSIGNED NOT NULL,
  total INT UNSIGNED NOT NULL,
  payment_method VARCHAR(30) NOT NULL,
  payment_status VARCHAR(30) NOT NULL DEFAULT 'pending',
  shipping_service VARCHAR(80) NOT NULL,
  shipping_destination VARCHAR(255) NOT NULL,
  proof_path VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT sales_user_fk FOREIGN KEY (user_id) REFERENCES users(id),
  KEY sales_created_at_idx (created_at),
  KEY sales_status_created_idx (payment_status, created_at)
);

CREATE TABLE IF NOT EXISTS sale_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sale_id BIGINT UNSIGNED NOT NULL,
  product_id INT NULL,
  product_name VARCHAR(100) NOT NULL,
  unit_price INT UNSIGNED NOT NULL,
  quantity SMALLINT UNSIGNED NOT NULL,
  CONSTRAINT sale_items_sale_fk FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE,
  KEY sale_items_product_idx (product_id)
);

INSERT INTO products (name, category, description, price, image_path, accent) VALUES
('Sabun Cair Herbal Az-Zahra', 'Perawatan tubuh', 'Sabun cair herbal untuk membersihkan dan menyegarkan kulit dengan lembut setiap hari.', 20000, 'assets/products/Sabun-Cair-Herbal-Az-Zahra.png', 4293507401),
('Lulur Kuning Sekar Sari Original', 'Perawatan tubuh', 'Lulur rempah untuk membantu menghaluskan, membersihkan, dan merawat kulit agar tampak lebih cerah.', 64999, 'assets/products/lulur-kuning.png', 4292326797),
('Lulur Rempah Hitam', 'Perawatan tubuh', 'Lulur rempah untuk membantu mengangkat sel kulit mati dan membuat kulit terasa lebih bersih serta lembut.', 14999, 'assets/products/lulur-rempah-hitam.png', 4285355334),
('Facial Peeling Scrub Rempah', 'Perawatan wajah', 'Scrub wajah berbahan rempah untuk membantu membersihkan kulit dan mengangkat sel kulit mati dengan lembut.', 13999, 'assets/products/facial-peeling-scrub-rempah.png', 4290344522),
('Deodorant Spray Yasmin Refill', 'Perawatan tubuh', 'Deodoran untuk membantu menjaga kesegaran tubuh dan memberikan rasa percaya diri sepanjang hari.', 69999, 'assets/products/deodorant-teen.png', 4287477130),
('Herbal Body and Facial Ball Compress Manisha', 'Perawatan tubuh', 'Kompres herbal untuk membantu memberikan sensasi rileks pada perawatan tubuh dan wajah.', 19999, 'assets/products/Herbal-Body-and-Facial-Ball-Compress-Manisha.png', 4288923244);
