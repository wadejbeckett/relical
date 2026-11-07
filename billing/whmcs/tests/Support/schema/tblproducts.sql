-- tblproducts: structure only, never rows.
-- Columns: those WHMCS's database reference and the module need (a
-- product's group, read by the daily reconciliation to see which hosting
-- lines Agency Discount's product_groups setting counts), not yet read from
-- a WHMCS installation; W24 compares them with SHOW CREATE TABLE and
-- completes them.
CREATE TABLE `tblproducts` (
  `id` int(10) NOT NULL AUTO_INCREMENT,
  `type` text COLLATE utf8_unicode_ci NOT NULL,
  `gid` int(10) NOT NULL,
  `name` text COLLATE utf8_unicode_ci NOT NULL,
  PRIMARY KEY (`id`),
  KEY `gid` (`gid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
