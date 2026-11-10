-- Promaker Stock — schema (MySQL 5.7+ / MariaDB 10.3+)
-- Run by public/install.php. Statements are split on ";" at end of line.

CREATE TABLE IF NOT EXISTS settings (
  `key`   VARCHAR(64) NOT NULL PRIMARY KEY,
  `value` TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS devices (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(80) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  last_seen  DATETIME NULL,
  revoked    TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY uq_devices_token (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
  id  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ip  VARCHAR(45) NOT NULL,
  ts  DATETIME NOT NULL,
  KEY ix_login_attempts (ip, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS push_subscriptions (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  device_id  INT UNSIGNED NOT NULL,
  endpoint   VARCHAR(700) NOT NULL,
  `keys`     TEXT NOT NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_push_endpoint (endpoint(255)),
  CONSTRAINT fk_push_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS brands (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name                VARCHAR(80) NOT NULL,
  default_weight_g    INT UNSIGNED NOT NULL DEFAULT 1000,
  default_diameter_mm DECIMAL(4,2) NOT NULL DEFAULT 1.75,
  UNIQUE KEY uq_brands_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cabinets (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  code        VARCHAR(8) NOT NULL,
  name        VARCHAR(80) NULL,
  description VARCHAR(255) NULL,
  brand_id    INT UNSIGNED NULL,
  row_count   TINYINT UNSIGNED NOT NULL DEFAULT 8,
  last_row_is_floor TINYINT(1) NOT NULL DEFAULT 0,
  sort        INT NOT NULL DEFAULT 0,
  UNIQUE KEY uq_cabinets_code (code),
  CONSTRAINT fk_cabinets_brand FOREIGN KEY (brand_id) REFERENCES brands(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cabinet_columns (
  cabinet_id INT UNSIGNED NOT NULL,
  idx        TINYINT UNSIGNED NOT NULL,
  name       VARCHAR(80) NULL,
  PRIMARY KEY (cabinet_id, idx),
  CONSTRAINT fk_cabcols_cabinet FOREIGN KEY (cabinet_id) REFERENCES cabinets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS products (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  brand_id         INT UNSIGNED NOT NULL,
  material         VARCHAR(80) NOT NULL,
  color            VARCHAR(120) NOT NULL,
  weight_g         INT UNSIGNED NOT NULL,
  diameter_mm      DECIMAL(4,2) NOT NULL,
  woo_product_id   BIGINT UNSIGNED NULL,
  woo_variation_id BIGINT UNSIGNED NULL,
  not_on_site      TINYINT(1) NOT NULL DEFAULT 0,
  display_hex      CHAR(7) NULL,
  shelf_count      INT UNSIGNED NOT NULL DEFAULT 0,
  cell_id          INT UNSIGNED NULL,
  waiting_for_cell TINYINT(1) NOT NULL DEFAULT 0,
  created_at       DATETIME NOT NULL,
  UNIQUE KEY uq_products_cell (cell_id),
  UNIQUE KEY uq_products_identity (brand_id, material, color, weight_g, diameter_mm),
  KEY ix_products_woo (woo_product_id, woo_variation_id),
  CONSTRAINT fk_products_brand FOREIGN KEY (brand_id) REFERENCES brands(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cells (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  cabinet_id INT UNSIGNED NOT NULL,
  col_idx    TINYINT UNSIGNED NOT NULL,
  row_letter CHAR(1) NOT NULL,
  product_id INT UNSIGNED NULL,
  UNIQUE KEY uq_cells_addr (cabinet_id, col_idx, row_letter),
  UNIQUE KEY uq_cells_product (product_id),
  CONSTRAINT fk_cells_cabinet FOREIGN KEY (cabinet_id) REFERENCES cabinets(id) ON DELETE CASCADE,
  CONSTRAINT fk_cells_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS aliases (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  brand_id        INT UNSIGNED NOT NULL,
  normalized_text VARCHAR(190) NOT NULL,
  product_id      INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_aliases (brand_id, normalized_text),
  CONSTRAINT fk_aliases_brand FOREIGN KEY (brand_id) REFERENCES brands(id) ON DELETE CASCADE,
  CONSTRAINT fk_aliases_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS woo_items (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  woo_product_id   BIGINT UNSIGNED NOT NULL,
  woo_variation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  name             VARCHAR(255) NOT NULL,
  sku              VARCHAR(120) NULL,
  stock_status     VARCHAR(20) NULL,
  synced_at        DATETIME NOT NULL,
  UNIQUE KEY uq_woo_items (woo_product_id, woo_variation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shipments (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  brand_id            INT UNSIGNED NOT NULL,
  arrival_date        DATE NOT NULL,
  default_weight_g    INT UNSIGNED NOT NULL,
  default_diameter_mm DECIMAL(4,2) NOT NULL,
  pdf_path            VARCHAR(255) NULL,
  is_manual           TINYINT(1) NOT NULL DEFAULT 0,
  created_at          DATETIME NOT NULL,
  CONSTRAINT fk_shipments_brand FOREIGN KEY (brand_id) REFERENCES brands(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS segments (
  id        TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  is_corner TINYINT(1) NOT NULL DEFAULT 0,
  map_col   TINYINT UNSIGNED NOT NULL,
  map_row   TINYINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS slots (
  id         VARCHAR(8) NOT NULL PRIMARY KEY,
  segment_id TINYINT UNSIGNED NOT NULL,
  level      ENUM('B','T') NOT NULL,
  pos        ENUM('FR','FL','BR','BL','R','M','L') NOT NULL,
  CONSTRAINT fk_slots_segment FOREIGN KEY (segment_id) REFERENCES segments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pallets (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  shipment_id INT UNSIGNED NOT NULL,
  doc_number  VARCHAR(16) NOT NULL,
  tag_id      TINYINT UNSIGNED NULL,
  slot_id     VARCHAR(8) NULL,
  status      ENUM('waiting_tag','active','archived') NOT NULL DEFAULT 'waiting_tag',
  created_at  DATETIME NOT NULL,
  UNIQUE KEY uq_pallets_slot (slot_id),
  UNIQUE KEY uq_pallets_tag (tag_id),
  KEY ix_pallets_status (status),
  CONSTRAINT fk_pallets_shipment FOREIGN KEY (shipment_id) REFERENCES shipments(id),
  CONSTRAINT fk_pallets_slot FOREIGN KEY (slot_id) REFERENCES slots(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tags (
  id         TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  color_name VARCHAR(40) NOT NULL,
  color_hex  CHAR(7) NOT NULL,
  sub_number TINYINT UNSIGNED NOT NULL,
  pallet_id  INT UNSIGNED NULL,
  UNIQUE KEY uq_tags_pallet (pallet_id),
  CONSTRAINT fk_tags_pallet FOREIGN KEY (pallet_id) REFERENCES pallets(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pallet_lines (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  pallet_id         INT UNSIGNED NOT NULL,
  product_id        INT UNSIGNED NOT NULL,
  cartons           INT UNSIGNED NOT NULL DEFAULT 0,
  spools_per_carton INT UNSIGNED NOT NULL DEFAULT 1,
  UNIQUE KEY uq_lines (pallet_id, product_id),
  KEY ix_lines_product (product_id),
  CONSTRAINT fk_lines_pallet FOREIGN KEY (pallet_id) REFERENCES pallets(id) ON DELETE CASCADE,
  CONSTRAINT fk_lines_product FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Journal. Rows are never deleted; an undo is a new row linked both ways
-- (original.undone_by_movement_id -> inverse, inverse.undo_of_movement_id -> original).
-- `spools` freezes spools-per-carton at the time of a carton movement, and
-- `tag_id` records which tag a tag_assign / tag_release was about, so undo stays exact.
CREATE TABLE IF NOT EXISTS movements (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ts                    DATETIME NOT NULL,
  device_id             INT UNSIGNED NULL,
  type                  ENUM('carton_to_shelf','carton_wholesale','carton_to_pallet','carton_add','line_add',
                             'shelf_add_manual','shelf_set_count','order_completed','order_reversed',
                             'tag_assign','tag_release','pallet_move','count_session') NOT NULL,
  product_id            INT UNSIGNED NULL,
  from_pallet_id        INT UNSIGNED NULL,
  to_pallet_id          INT UNSIGNED NULL,
  from_slot             VARCHAR(8) NULL,
  to_slot               VARCHAR(8) NULL,
  swapped_pallet_id     INT UNSIGNED NULL,
  cell_id               INT UNSIGNED NULL,
  tag_id                TINYINT UNSIGNED NULL,
  qty                   INT NOT NULL DEFAULT 0,
  unit                  ENUM('carton','spool') NULL,
  spools                INT NULL,
  woo_order_id          BIGINT UNSIGNED NULL,
  undone_by_movement_id BIGINT UNSIGNED NULL,
  undo_of_movement_id   BIGINT UNSIGNED NULL,
  flagged               TINYINT(1) NOT NULL DEFAULT 0,
  note                  VARCHAR(255) NULL,
  KEY ix_mov_ts (ts),
  KEY ix_mov_type (type, id),
  KEY ix_mov_product (product_id),
  KEY ix_mov_from_pallet (from_pallet_id),
  KEY ix_mov_to_pallet (to_pallet_id),
  KEY ix_mov_order (woo_order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS processed_orders (
  woo_order_id   BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  status_applied VARCHAR(20) NOT NULL,
  applied_at     DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
