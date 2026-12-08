-- 4.42.0: the Mac app records calls (Zoom, FaceTime, Teams, Remote Incident Manager, any app's
-- sound) together with the staff member's microphone, as well as a session in the room. A note
-- drafted from a recording says which: mode is 'room' (the microphone only, as every recording
-- before 4.42.0) or 'call', and call_source is the name of the app the call's sound came from
-- (for example "zoom.us"), only for a call. As before, no audio or transcript is kept here.
-- Safe to run again.
ALTER TABLE `note_recordings` ADD COLUMN IF NOT EXISTS `mode` varchar(10) NOT NULL DEFAULT 'room' AFTER `spoken_notice`;
ALTER TABLE `note_recordings` ADD COLUMN IF NOT EXISTS `call_source` varchar(60) DEFAULT NULL AFTER `mode`;

INSERT INTO `settings` (`name`, `value`) VALUES ('schema_version', '4.42.0') ON DUPLICATE KEY UPDATE `value` = '4.42.0';
