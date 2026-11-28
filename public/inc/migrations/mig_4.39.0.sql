-- 4.39.0: Microsoft sign-in in the phone apps. Microsoft still returns to the website (sso.php),
-- which hands the result to the app with a one-time code that only the app that started the
-- sign-in can redeem (its PKCE verifier). Only the code's SHA-256 is kept; a code lasts 2
-- minutes, is used once, and cron/daily_alerts.php removes rows older than a day. A code
-- carries either the user it signs in (with the Microsoft identity it signed in with) or the
-- website's own message for a refused sign-in.
-- Safe to run again.
CREATE TABLE IF NOT EXISTS `api_sso_codes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code_hash` char(64) NOT NULL,
  `challenge` char(43) NOT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `entra_oid` varchar(64) DEFAULT NULL,
  `message` varchar(500) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `code_hash` (`code_hash`),
  KEY `expires_at` (`expires_at`),
  KEY `created_at` (`created_at`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `fk_ssocode_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
-- When a person's phone sessions were last ended: a confirmation page already open in the
-- phone's browser cannot hand the app a new sign-in after that.
ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `api_revoked_at` datetime DEFAULT NULL AFTER `session_epoch`;

INSERT INTO `settings` (`name`, `value`) VALUES ('schema_version', '4.39.0') ON DUPLICATE KEY UPDATE `value` = '4.39.0';
