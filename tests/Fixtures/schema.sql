-- Sanitized MySQL schema for KCB integration tests (no member PII).

SET FOREIGN_KEY_CHECKS = 0;

DROP TRIGGER IF EXISTS `insert_hash`;
DROP TABLE IF EXISTS `kcb_address`;
DROP TABLE IF EXISTS `kcb_email_address`;
DROP TABLE IF EXISTS `kcb_instrument`;
DROP TABLE IF EXISTS `kcb_login_cd`;
DROP TABLE IF EXISTS `kcb_member_auth`;
DROP TABLE IF EXISTS `kcb_logon_audit`;
DROP TABLE IF EXISTS `kcb_music_last_played`;
DROP TABLE IF EXISTS `kcb_music`;
DROP TABLE IF EXISTS `kcb_homepage_messages`;
DROP TABLE IF EXISTS `kcb_schedule`;
DROP TABLE IF EXISTS `kcb_members`;
DROP TABLE IF EXISTS `lkp_account_type`;
DROP TABLE IF EXISTS `lkp_instrument`;
DROP TABLE IF EXISTS `lkp_message_type`;
DROP TABLE IF EXISTS `lkp_music_genre`;
DROP TABLE IF EXISTS `lkp_officer_positions`;

CREATE TABLE `lkp_account_type` (
  `account_type_uid` int NOT NULL AUTO_INCREMENT,
  `account_type` varchar(100) NOT NULL,
  PRIMARY KEY (`account_type_uid`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE `lkp_instrument` (
  `instrument` varchar(15) NOT NULL,
  `display_text` varchar(50) NOT NULL,
  PRIMARY KEY (`instrument`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE `lkp_message_type` (
  `message_type` varchar(10) NOT NULL,
  `sort_order` int NOT NULL,
  PRIMARY KEY (`message_type`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE `lkp_music_genre` (
  `genre` varchar(255) NOT NULL,
  `sort_order` int NOT NULL,
  PRIMARY KEY (`genre`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE `lkp_officer_positions` (
  `office` varchar(25) NOT NULL,
  `sort_order` int NOT NULL,
  UNIQUE KEY `office` (`office`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE `kcb_members` (
  `UID` int NOT NULL AUTO_INCREMENT,
  `accountType` int NOT NULL DEFAULT '0',
  `pending_info` tinyint(1) NOT NULL DEFAULT '0',
  `activation_token` varchar(64) DEFAULT NULL,
  `activated_dt_tm` datetime DEFAULT NULL,
  `info_completed_dt_tm` datetime DEFAULT NULL,
  `reminder_count` int NOT NULL DEFAULT '0',
  `last_reminder_dt_tm` datetime DEFAULT NULL,
  `office` varchar(25) DEFAULT NULL,
  `firstName` varchar(50) NOT NULL,
  `lastName` varchar(50) NOT NULL,
  `text` varchar(10) DEFAULT NULL,
  `carrier` varchar(25) DEFAULT NULL,
  `displayFullName` int NOT NULL DEFAULT '0',
  `ip_address` varchar(255) DEFAULT NULL,
  `lastLogon` datetime DEFAULT NULL,
  `logonCount` int NOT NULL DEFAULT '0',
  `emergency_contact_name` varchar(255) DEFAULT NULL,
  `emergency_contact_phone` varchar(10) DEFAULT NULL,
  `estbd_by` varchar(255) NOT NULL,
  `estbd_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `lst_updtd_by` varchar(255) NOT NULL,
  `lst_tran_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `disabled_dt_tm` timestamp NULL DEFAULT NULL,
  `disabled` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`UID`),
  KEY `accountType` (`accountType`),
  KEY `office` (`office`),
  KEY `IDX_firstname_lastname` (`lastName`, `firstName`),
  KEY `IDX_disabled_accountType` (`disabled`, `accountType`),
  KEY `idx_kcb_members_activation_token` (`activation_token`),
  KEY `idx_kcb_members_pending_info` (`pending_info`, `disabled`, `accountType`),
  CONSTRAINT `KCB_Members_ibfk_1` FOREIGN KEY (`accountType`) REFERENCES `lkp_account_type` (`account_type_uid`) ON DELETE CASCADE,
  CONSTRAINT `KCB_Members_ibfk_2` FOREIGN KEY (`office`) REFERENCES `lkp_officer_positions` (`office`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE `kcb_address` (
  `UID` int NOT NULL AUTO_INCREMENT,
  `member_uid` int NOT NULL,
  `address1` varchar(255) NOT NULL,
  `address2` varchar(255) DEFAULT NULL,
  `city` varchar(100) NOT NULL,
  `state` varchar(2) NOT NULL,
  `zip` varchar(5) NOT NULL,
  `home_phone` varchar(10) DEFAULT NULL,
  `estbd_by` varchar(255) NOT NULL,
  `estbd_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `lst_updtd_by` varchar(255) NOT NULL,
  `lst_tran_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`UID`),
  KEY `IDX_member_uid` (`member_uid`),
  CONSTRAINT `KCB_Address_ibfk_1` FOREIGN KEY (`member_uid`) REFERENCES `kcb_members` (`UID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE `kcb_email_address` (
  `UID` int NOT NULL AUTO_INCREMENT,
  `member_uid` int NOT NULL,
  `email_address` varchar(100) NOT NULL,
  `estbd_by` varchar(255) NOT NULL,
  `actv_flg` tinyint(1) NOT NULL DEFAULT '1',
  `estbd_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `lst_updtd_by` varchar(255) NOT NULL,
  `lst_tran_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `email_hash` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`UID`),
  KEY `member_uid` (`member_uid`),
  KEY `IDX_emailaddress` (`email_address`),
  CONSTRAINT `KCB_email_address_ibfk_1` FOREIGN KEY (`member_uid`) REFERENCES `kcb_members` (`UID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TRIGGER `insert_hash` BEFORE INSERT ON `kcb_email_address`
FOR EACH ROW SET NEW.`email_hash` = SHA2(NEW.`email_address`, 256);

CREATE TABLE `kcb_instrument` (
  `UID` int NOT NULL AUTO_INCREMENT,
  `member_uid` int NOT NULL,
  `instrument` varchar(25) NOT NULL,
  `estbd_by` varchar(255) NOT NULL,
  `estbd_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `lst_updtd_by` varchar(255) NOT NULL,
  `lst_tran_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`UID`),
  KEY `member_uid` (`member_uid`),
  KEY `instrument` (`instrument`),
  CONSTRAINT `KCB_instrument_ibfk_1` FOREIGN KEY (`member_uid`) REFERENCES `kcb_members` (`UID`) ON DELETE CASCADE,
  CONSTRAINT `KCB_instrument_ibfk_2` FOREIGN KEY (`instrument`) REFERENCES `lkp_instrument` (`instrument`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE `kcb_login_cd` (
  `KCB_Members_UID` int NOT NULL,
  `auth_cd` char(6) NOT NULL,
  `invalid_count` int NOT NULL DEFAULT '0',
  `ip_address` varchar(45) NOT NULL,
  `estbd_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `lst_tran_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`KCB_Members_UID`),
  UNIQUE KEY `KCB_login_cd_UNK` (`KCB_Members_UID`),
  KEY `KCB_login_cd_IDX` (`KCB_Members_UID`),
  CONSTRAINT `kcb_members_login_cd_member_uid` FOREIGN KEY (`KCB_Members_UID`) REFERENCES `kcb_members` (`UID`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE `kcb_member_auth` (
  `uid` int NOT NULL AUTO_INCREMENT,
  `member_uid` int NOT NULL,
  `auth_cd_guid` varchar(36) NOT NULL,
  `estbd_by` varchar(255) NOT NULL,
  `estbd_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `lst_updtd_by` varchar(255) NOT NULL,
  `lst_tran_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`uid`),
  UNIQUE KEY `Member_Auth_Cd_UNK` (`member_uid`, `auth_cd_guid`),
  KEY `KCB_member_auth_IDX` (`member_uid`),
  CONSTRAINT `kcb_member_auth_member_uid` FOREIGN KEY (`member_uid`) REFERENCES `kcb_members` (`UID`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE `kcb_logon_audit` (
  `UID` int NOT NULL AUTO_INCREMENT,
  `valid` varchar(100) NOT NULL,
  `logonValue` varchar(255) NOT NULL,
  `estbd_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`UID`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE `kcb_homepage_messages` (
  `uid` int NOT NULL AUTO_INCREMENT,
  `title` varchar(100) NOT NULL,
  `message` varchar(2000) NOT NULL,
  `message_type` varchar(10) NOT NULL,
  `start_dt` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `end_dt` timestamp NOT NULL DEFAULT '2034-12-31 15:59:59',
  `estbd_by` varchar(255) NOT NULL,
  `estbd_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `lst_updtd_by` varchar(255) NOT NULL,
  `lst_tran_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`uid`),
  KEY `FK_homepage_message_message_type` (`message_type`),
  KEY `IDX_startdate_enddate` (`start_dt`, `end_dt`),
  CONSTRAINT `FK_homepage_message_message_type` FOREIGN KEY (`message_type`) REFERENCES `lkp_message_type` (`message_type`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE `kcb_music` (
  `UID` int NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `notes` varchar(2000) DEFAULT NULL,
  `music_link` varchar(2000) DEFAULT NULL,
  `actv_flg` tinyint(1) NOT NULL DEFAULT '1',
  `genre` varchar(255) NOT NULL,
  `estbd_by` varchar(255) NOT NULL,
  `estbd_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `lst_updtd_by` varchar(255) NOT NULL,
  `lst_tran_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`UID`),
  KEY `FK_genre_music_genre` (`genre`),
  CONSTRAINT `FK_genre_music_genre` FOREIGN KEY (`genre`) REFERENCES `lkp_music_genre` (`genre`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE `kcb_music_last_played` (
  `UID` int NOT NULL AUTO_INCREMENT,
  `music_uid` int NOT NULL,
  `last_played` timestamp NULL DEFAULT NULL,
  `estbd_by` varchar(255) NOT NULL,
  `estbd_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `lst_updtd_by` varchar(255) NOT NULL,
  `lst_tran_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`UID`),
  UNIQUE KEY `Music_UID_UNK` (`music_uid`, `last_played`),
  CONSTRAINT `KCB_music_last_played_ibfk_1` FOREIGN KEY (`music_uid`) REFERENCES `kcb_music` (`UID`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE `kcb_schedule` (
  `UID` int NOT NULL AUTO_INCREMENT,
  `Title` varchar(255) NOT NULL,
  `concertBegin` datetime NOT NULL,
  `pants` tinyint(1) NOT NULL COMMENT '0 for black; 1 for tan',
  `chair` tinyint(1) NOT NULL COMMENT '0 for no; 1 for yes',
  `address` varchar(255) NOT NULL,
  `estbd_by` varchar(255) NOT NULL,
  `estbd_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `lst_updtd_by` varchar(255) NOT NULL,
  `lst_tran_dt_tm` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`UID`),
  KEY `IDX_concertBegin` (`concertBegin`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

SET FOREIGN_KEY_CHECKS = 1;
