-- PÉLDAADATOK, NEM VÉGLEGESEK. Forrás: az enidombeaval.hu 2026-12-27-i állapota.
-- Árakat, bérletfajtákat, érvényességet és időpontokat az oktatóval egyeztetni kell.
SET NAMES utf8mb4;
INSERT INTO locations (id, name, address) VALUES
 (1,'Pilates Human-Net Ház','Nyíregyháza, Semmelweis u. 24.'),
 (2,'Pilates Nyírpazony','Nyírpazony, Vasvári Pál u. 32.'),
 (3,'Pilates Rozsrétszőlő','Rozsrétszőlő, Rozsrétbokori út 17.'),
 (4,'Pilates Mentorállás','Nyíregyháza, Szent István utca 32.');
INSERT INTO schedule_rules (location_id, weekday, start_time, duration_min, capacity, price_huf) VALUES
 (1,2,'18:00',60,22,2500),
 (1,4,'18:00',60,22,2500),
 (3,5,'17:30',60,15,2500),
 (4,3,'17:30',60,12,2500);
-- Nyírpazony: hétfő, 15 fő, de a kezdés ideje nincs kiírva az oldalon, ezért kimaradt.
INSERT INTO pass_types (name, credits, price_huf, validity_days) VALUES
 ('PÉLDA 1 alkalmas',1,2500,NULL),
 ('PÉLDA 5 alkalmas',5,12500,NULL),
 ('PÉLDA 10 alkalmas',10,25000,NULL);
