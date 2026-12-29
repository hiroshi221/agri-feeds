-- Run once against the existing AgriFeeds database to track rider availability.
ALTER TABLE drivers
    ADD COLUMN last_seen_at DATETIME DEFAULT NULL AFTER last_location_at;
