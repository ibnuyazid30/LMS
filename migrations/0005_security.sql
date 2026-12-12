-- Fase 6: hardening. session_epoch naik setiap sandi diganti/direset; sesi yang membawa
-- epoch lama dianggap berakhir (AuthMiddleware), sehingga sesi di perangkat lain ikut keluar.

ALTER TABLE users ADD COLUMN session_epoch integer NOT NULL DEFAULT 0;
