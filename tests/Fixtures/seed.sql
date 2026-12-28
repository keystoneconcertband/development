-- Non-PII reference lookup data and deterministic synthetic test fixtures.
SET @kcb_prev_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'NO_AUTO_VALUE_ON_ZERO');

INSERT INTO `lkp_account_type` (`account_type_uid`, `account_type`) VALUES
(0, 'Regular User'),
(1, 'Admin User'),
(2, 'Board Member'),
(3, 'Pending User');

INSERT INTO `lkp_instrument` (`instrument`, `display_text`) VALUES
('baritone', 'Baritone'),
('bassClarinet', 'Bass Clarinet'),
('bassoon', 'Bassoon'),
('clarinet', 'Clarinet'),
('conductor', 'Conductor'),
('flute', 'Flute'),
('frenchHorn', 'French Horn'),
('oboe', 'Oboe'),
('percussion', 'Percussion'),
('saxophone', 'Saxophone'),
('trombone', 'Trombone'),
('trumpet', 'Trumpet'),
('tuba', 'Tuba');

INSERT INTO `lkp_message_type` (`message_type`, `sort_order`) VALUES
('Important', 20),
('Regular', 10);

INSERT INTO `lkp_music_genre` (`genre`, `sort_order`) VALUES
('Blues', 20),
('Christian and Gospel', 30),
('Classical', 40),
('Concert Band', 45),
('Country', 50),
('Dance', 60),
('Electronic', 70),
('Folk Songs and Sprituals', 80),
('Gospel', 90),
('Holiday', 100),
('Jazz', 110),
('Latino', 120),
('March', 130),
('Medleys', 135),
('Opera', 140),
('Patriotic', 150),
('Pop', 160),
('R&B/Soul', 170),
('Rag', 180),
('Rock', 190),
('Show Tunes', 220),
('Singer/Songwriter', 200),
('Soundtrack', 210),
('Unknown', 10),
('Video Game', 230),
('World', 240);

INSERT INTO `lkp_officer_positions` (`office`, `sort_order`) VALUES
('Board Member', 10),
('Ex Officio', 6),
('Librarian', 7),
('Past Board Member', 20),
('Past President', 21),
('President', 1),
('Secretary', 4),
('Treasurer', 3),
('Vice President', 2),
('Webmaster', 5);

-- Synthetic members (no real PII)
INSERT INTO `kcb_members` (
  `UID`, `accountType`, `pending_info`, `activation_token`, `office`, `firstName`, `lastName`,
  `text`, `carrier`, `displayFullName`, `ip_address`, `emergency_contact_name`, `emergency_contact_phone`,
  `estbd_by`, `lst_updtd_by`, `disabled`
) VALUES
(1, 0, 0, NULL, NULL, 'Alex', 'Musician', '7175550101', NULL, 1, '192.0.2.1', 'Pat Emergency', '7175550199', 'test_seed', 'test_seed', 0),
(2, 1, 0, NULL, 'Webmaster', 'Jordan', 'Admin', '7175550102', NULL, 1, '192.0.2.2', 'Sam Emergency', '7175550198', 'test_seed', 'test_seed', 0),
(3, 3, 0, NULL, NULL, 'Casey', 'Applicant', NULL, NULL, 0, '192.0.2.3', NULL, NULL, 'JOIN_REQUEST', 'JOIN_REQUEST', 0),
(4, 0, 0, NULL, NULL, 'Morgan', 'Former', NULL, NULL, 0, '192.0.2.4', NULL, NULL, 'test_seed', 'test_seed', 1);

INSERT INTO `kcb_address` (`member_uid`, `address1`, `address2`, `city`, `state`, `zip`, `home_phone`, `estbd_by`, `lst_updtd_by`) VALUES
(1, '100 Band Way', NULL, 'Mechanicsburg', 'PA', '17055', '7175550111', 'test_seed', 'test_seed'),
(2, '200 Concert Ave', 'Suite 2', 'Carlisle', 'PA', '17013', '7175550112', 'test_seed', 'test_seed');

INSERT INTO `kcb_email_address` (`member_uid`, `email_address`, `estbd_by`, `actv_flg`, `lst_updtd_by`) VALUES
(1, 'musician@test.example', 'test_seed', 1, 'test_seed'),
(2, 'admin@test.example', 'test_seed', 1, 'test_seed'),
(3, 'pending@test.example', 'JOIN_REQUEST', 1, 'JOIN_REQUEST'),
(4, 'former@test.example', 'test_seed', 0, 'test_seed');

INSERT INTO `kcb_instrument` (`member_uid`, `instrument`, `estbd_by`, `lst_updtd_by`) VALUES
(1, 'clarinet', 'test_seed', 'test_seed'),
(2, 'trumpet', 'test_seed', 'test_seed'),
(3, 'flute', 'JOIN_REQUEST', 'JOIN_REQUEST'),
(4, 'tuba', 'test_seed', 'test_seed');

INSERT INTO `kcb_schedule` (`Title`, `concertBegin`, `pants`, `chair`, `address`, `estbd_by`, `lst_updtd_by`) VALUES
('Upcoming Summer Concert', CONCAT(YEAR(CURRENT_TIMESTAMP), '-12-31 23:59:00'), 0, 1, 'Memorial Park, Mechanicsburg, PA', 'test_seed', 'test_seed'),
('Past Spring Concert', DATE_SUB(NOW(), INTERVAL 30 DAY), 1, 0, 'Civic Hall, Harrisburg, PA', 'test_seed', 'test_seed');

INSERT INTO `kcb_homepage_messages` (`title`, `message`, `message_type`, `start_dt`, `end_dt`, `estbd_by`, `lst_updtd_by`) VALUES
('Rehearsal Reminder', 'Please bring black folders this Tuesday.', 'Regular', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 30 DAY), 'test_seed', 'test_seed'),
('Urgent Weather Notice', 'Check email before leaving for rehearsal.', 'Important', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 7 DAY), 'test_seed', 'test_seed');

INSERT INTO `kcb_music` (`title`, `notes`, `music_link`, `actv_flg`, `genre`, `estbd_by`, `lst_updtd_by`) VALUES
('Stars and Stripes Test March', 'Standard concert arrangement', '/assets/docs/sample.pdf', 1, 'March', 'test_seed', 'test_seed'),
('Archived Waltz', 'Inactive test piece', '/assets/docs/archived.pdf', 0, 'Classical', 'test_seed', 'test_seed');

SET SESSION sql_mode = @kcb_prev_sql_mode;
