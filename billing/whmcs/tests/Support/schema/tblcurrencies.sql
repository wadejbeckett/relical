-- tblcurrencies: structure only, never rows.
-- Columns: those WHMCS's API reference and the module need, not yet read
-- from a WHMCS installation (plan 5.3 items 11 and 15); W24 compares them
-- with SHOW CREATE TABLE and completes them.
CREATE TABLE `tblcurrencies` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` text COLLATE utf8_unicode_ci NOT NULL,
  `prefix` text COLLATE utf8_unicode_ci NOT NULL,
  `suffix` text COLLATE utf8_unicode_ci NOT NULL,
  `format` int(1) NOT NULL,
  `rate` decimal(10,5) NOT NULL DEFAULT '1.00000',
  `default` int(1) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
