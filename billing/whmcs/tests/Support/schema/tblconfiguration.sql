-- tblconfiguration: structure only, never rows.
-- Columns: those WHMCS's API reference and the module need, not yet read
-- from a WHMCS installation (plan 5.3 items 11 and 15); W24 compares them
-- with SHOW CREATE TABLE and completes them.
CREATE TABLE `tblconfiguration` (
  `setting` varchar(64) COLLATE utf8_unicode_ci NOT NULL,
  `value` text COLLATE utf8_unicode_ci NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
  `updated_at` timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY (`setting`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
