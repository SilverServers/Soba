-- Settings -> General had an "Administrator email" box that nothing read. It is
-- gone, and so is what it kept. Security's alerts and the shop's messages go
-- where their own boxes say.
DELETE FROM options WHERE option_key = 'admin_email';
