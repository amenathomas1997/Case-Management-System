-- 4.45.0: practice quizzes a staff member delivers to a client in the client portal. A quiz
-- belongs to a training track. It is written by hand or drafted by the AI assistant from a topic,
-- a curriculum skill or the track's recent session notes, and it stays a draft that no client can
-- see until a staff member has ticked every question as reviewed and assigned it. The client
-- answers it in the portal as often as they like while it is assigned, and every attempt is kept.
-- Three tables, all new: nothing existing is changed. Safe to run again.
CREATE TABLE IF NOT EXISTS `client_quizzes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `track_id` int(10) unsigned NOT NULL,
  `title` varchar(190) NOT NULL,
  `intro` text DEFAULT NULL,
  `language` enum('en','es') NOT NULL DEFAULT 'en',
  `source` enum('manual','topic','skill','notes') NOT NULL DEFAULT 'manual',
  `topic` varchar(500) DEFAULT NULL,
  `skill_id` int(10) unsigned DEFAULT NULL,
  `status` enum('Draft','Assigned','Closed') NOT NULL DEFAULT 'Draft',
  `due_date` date DEFAULT NULL,
  `reviewed_by` int(10) unsigned DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `assigned_at` datetime DEFAULT NULL,
  `ai_usage_id` int(10) unsigned DEFAULT NULL,
  `email_notified` tinyint(1) NOT NULL DEFAULT 0,
  `sms_notified` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `track_status` (`track_id`,`status`),
  KEY `fk_quiz_skill` (`skill_id`),
  CONSTRAINT `fk_quiz_track` FOREIGN KEY (`track_id`) REFERENCES `training_tracks` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_quiz_skill` FOREIGN KEY (`skill_id`) REFERENCES `curriculum_skills` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- One row per question. options is a JSON list of two to four answers, correct is the number of
-- the right one (1 to 4), and reviewed is the staff member's tick: a quiz is assigned only when
-- every question has it.
CREATE TABLE IF NOT EXISTS `client_quiz_questions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `quiz_id` int(10) unsigned NOT NULL,
  `sort` int(10) NOT NULL DEFAULT 0,
  `prompt` text NOT NULL,
  `options` text NOT NULL,
  `correct` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `explanation` text DEFAULT NULL,
  `reviewed` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `quiz_sort` (`quiz_id`,`sort`),
  CONSTRAINT `fk_quizq_quiz` FOREIGN KEY (`quiz_id`) REFERENCES `client_quizzes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- One row per attempt. answers is a JSON object of question id to the number of the answer
-- chosen. submitted_at is empty while the client has saved the quiz to finish later.
CREATE TABLE IF NOT EXISTS `client_quiz_attempts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `quiz_id` int(10) unsigned NOT NULL,
  `answers` text NOT NULL,
  `score` smallint(5) unsigned NOT NULL DEFAULT 0,
  `total` smallint(5) unsigned NOT NULL DEFAULT 0,
  `started_at` datetime NOT NULL DEFAULT current_timestamp(),
  `saved_at` datetime DEFAULT NULL,
  `submitted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `quiz_submitted` (`quiz_id`,`submitted_at`),
  CONSTRAINT `fk_quiza_quiz` FOREIGN KEY (`quiz_id`) REFERENCES `client_quizzes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `settings` (`name`, `value`) VALUES ('schema_version', '4.45.0') ON DUPLICATE KEY UPDATE `value` = '4.45.0';
