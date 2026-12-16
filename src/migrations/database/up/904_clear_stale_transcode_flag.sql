-- Live channels whose transcoding profile was removed kept enable_transcode = 1
-- (the stream form set it, never cleared it), so they still ran as transcoded:
-- no native remuxer, no source driver. Clear the flag where no profile is set.
UPDATE `streams` SET `enable_transcode` = 0
WHERE `type` = 1 AND `enable_transcode` = 1 AND (`transcode_profile_id` IS NULL OR `transcode_profile_id` = 0);
