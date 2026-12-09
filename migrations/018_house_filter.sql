-- Home Detroit buys only off-market houses of 1 to 4 units (v1.18.4).
ALTER TABLE properties ADD COLUMN dm_listed TINYINT NULL, ADD COLUMN dm_property_type VARCHAR(80) NULL;
-- Detroit classes other than improved residential (vacant land, condos, commercial, industrial) leave the pool now;
-- use codes (5+ family, garages, NEZ land) are applied as the parcel sync refreshes each parcel (due at once below).
UPDATE properties SET is_excluded = 1, exclude_reason = CONCAT('Not a 1-4 unit house: ', LEFT(property_class, 60)), needs_score = 1
 WHERE municipality = 'DETROIT' AND is_excluded = 0 AND property_class IS NOT NULL AND property_class <> 'RESIDENTIAL-IMPROVED';
UPDATE properties SET is_excluded = 1, exclude_reason = CONCAT('Not a 1-4 unit house: ', LEFT(property_class, 60)), needs_score = 1
 WHERE county = 'MACOMB' AND is_excluded = 0 AND property_class LIKE 'COMMERCIAL%';
UPDATE properties SET parcel_synced_at = '2000-01-01 00:00:00' WHERE municipality = 'DETROIT' AND is_excluded = 0 AND parcel_synced_at IS NOT NULL;
