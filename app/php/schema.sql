CREATE DATABASE IF NOT EXISTS attendance
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE attendance;

CREATE TABLE IF NOT EXISTS attendance (
  id BIGINT NOT NULL AUTO_INCREMENT,
  uid VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  staff_name VARCHAR(40) NOT NULL,
  device_id VARCHAR(80) NOT NULL,
  action ENUM('IN', 'OUT') NOT NULL,
  `timestamp` DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  INDEX attendance_timestamp_id_idx (`timestamp` DESC, id DESC),
  INDEX attendance_uid_timestamp_id_idx (uid, `timestamp` DESC, id DESC)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
