-- 4.40.0: a session recorded in the iPhone app and turned into a case note. The recording and its
-- transcript never reach the server: the phone turns speech into text itself, keeps the audio for
-- 30 days and sends only the note. This table keeps, for a note drafted from a recording, when it
-- was recorded and for how long, in which app, who recorded it, and when the staff member confirmed
-- that everyone on the session agreed to be recorded. One row per note; it goes with its note.
-- Safe to run again.
CREATE TABLE IF NOT EXISTS `note_recordings` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `note_id` int(10) unsigned NOT NULL,
  `recorded_by` int(10) unsigned DEFAULT NULL,
  `app` varchar(60) NOT NULL,
  `recorded_at` datetime NOT NULL,
  `duration_seconds` int(10) unsigned NOT NULL,
  `consent_confirmed_at` datetime NOT NULL,
  `spoken_notice` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `note_id` (`note_id`),
  KEY `recorded_by` (`recorded_by`),
  CONSTRAINT `fk_noterec_note` FOREIGN KEY (`note_id`) REFERENCES `client_notes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_noterec_user` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `settings` (`name`, `value`) VALUES ('schema_version', '4.40.0') ON DUPLICATE KEY UPDATE `value` = '4.40.0';
