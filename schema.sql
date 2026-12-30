CREATE DATABASE IF NOT EXISTS `opd_appointment`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `opd_appointment`;

-- 1. สรุปข้อมูลรายวัน (1 แถวต่อ 1 วันที่สั่งนัด)
CREATE TABLE IF NOT EXISTS `opd_days` (
  `appt_date`     DATE NOT NULL,
  `file_name`     TEXT NOT NULL,
  `uploaded_at`   DATETIME NOT NULL,
  `total_count`   INT NOT NULL DEFAULT 0,
  `removed_code`  INT NOT NULL DEFAULT 0,
  `removed_name`  INT NOT NULL DEFAULT 0,
  `both_count`    INT NOT NULL DEFAULT 0,
  `left_count`    INT NOT NULL DEFAULT 0,
  `hosps_json`    LONGTEXT NOT NULL,
  PRIMARY KEY (`appt_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. ข้อมูลสรุปการนัดหมาย แยกตามวันที่ / โรงพยาบาล / คลินิก / รหัสคลินิก / ช่วงเวลา
CREATE TABLE IF NOT EXISTS `opd_rows` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `appt_date`    DATE NOT NULL,
  `hosp`         VARCHAR(150) NOT NULL,
  `clinic_name`  VARCHAR(255) NOT NULL,
  `clinic_code`  VARCHAR(64) NOT NULL DEFAULT '',
  `bucket`       VARCHAR(32) NOT NULL,
  `appt_count`   INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_opd_rows_date_hosp` (`appt_date`, `hosp`),
  CONSTRAINT `fk_opd_rows_day`
    FOREIGN KEY (`appt_date`) REFERENCES `opd_days` (`appt_date`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. เงื่อนไขการตัดข้อมูล (รหัสคลินิกแยกตามโรงพยาบาล + คำในชื่อคลินิก)
CREATE TABLE IF NOT EXISTS `opd_rules` (
  `rule_key`    VARCHAR(50) NOT NULL,
  `rules_json`  LONGTEXT NOT NULL,
  `updated_at`  DATETIME NOT NULL,
  PRIMARY KEY (`rule_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `opd_rules` (`rule_key`, `rules_json`, `updated_at`)
VALUES ('default', '{"items":[],"keywords":[]}', UTC_TIMESTAMP());
