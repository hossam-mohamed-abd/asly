-- كتالوج النسخة: الأنواع وسعرها بس.
-- مفيش أرقام زجاجات ولا اسكرينات جاهزة: الأدمن بيعملهم من الشاشة.

INSERT IGNORE INTO `screen_types` (`slug`, `name_ar`, `name_en`, `sort_order`, `notes`, `is_active`) VALUES
('hd', 'HD', 'HD', 10, 'زجاج HD', 1),
('banda', 'باندا', 'Banda', 20, 'زجاج باندا', 1),
('privacy', 'برايفسي', 'Privacy', 30, 'مانع الرؤية الجانبية', 1);

INSERT IGNORE INTO `screen_type_prices` (`type_slug`, `size_tier`, `sell_price`, `cost_price`, `min_sell_price`) VALUES
('hd', 0, 100, 45, 90),
('banda', 0, 130, 60, 117),
('privacy', 0, 180, 90, 162);
