CREATE TABLE IF NOT EXISTS purchased_documents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    product_id INT NOT NULL,
    visitor_id INT NOT NULL,
    buyer_email VARCHAR(254) NOT NULL COMMENT 'Email stamped into the PDF footer',
    source_storage_key VARCHAR(128) NOT NULL COMMENT 'product_digital_assets.storage_key of the DOCX it was built from; a changed source invalidates the cache',
    storage_key VARCHAR(128) NOT NULL COMMENT 'Watermarked PDF under storage/purchases, never web-served',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_purchased_documents_buyer (product_id, visitor_id),
    CONSTRAINT fk_purchased_documents_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
