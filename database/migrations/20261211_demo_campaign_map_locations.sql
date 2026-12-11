-- DEMO DATA ONLY: these are approximate city-center markers, not campaign sites.
-- Only active campaigns with all location fields empty are updated.
UPDATE campaigns
SET
    location_name = CASE id
        WHEN 1 THEN 'Demo - Ha Noi (sample city marker)'
        WHEN 2 THEN 'Demo - Ho Chi Minh City (sample city marker)'
        WHEN 4 THEN 'Demo - Da Nang (sample city marker)'
        WHEN 5 THEN 'Demo - Hai Phong (sample city marker)'
        WHEN 6 THEN 'Demo - Can Tho (sample city marker)'
    END,
    latitude = CASE id
        WHEN 1 THEN 21.0285
        WHEN 2 THEN 10.8231
        WHEN 4 THEN 16.0544
        WHEN 5 THEN 20.8449
        WHEN 6 THEN 10.0452
    END,
    longitude = CASE id
        WHEN 1 THEN 105.8542
        WHEN 2 THEN 106.6297
        WHEN 4 THEN 108.2022
        WHEN 5 THEN 106.6881
        WHEN 6 THEN 105.7469
    END
WHERE status = 'active'
  AND id IN (1, 2, 4, 5, 6)
  AND location_name IS NULL
  AND latitude IS NULL
  AND longitude IS NULL;
