-- SCORM: paket SCORM 1.2 / 2004 sebagai jenis materi. Folder paket memakai html_dir,
-- file peluncur memakai html_entry. Jejak (nilai, status, posisi) per siswa di scorm_tracks.

ALTER TABLE materials DROP CONSTRAINT materials_kind_check;
ALTER TABLE materials ADD CONSTRAINT materials_kind_check CHECK (kind IN ('html', 'document', 'scorm'));
ALTER TABLE materials ADD COLUMN scorm_version text;
ALTER TABLE materials ADD COLUMN scorm_launch text;
ALTER TABLE materials ADD COLUMN scorm_query text NOT NULL DEFAULT '';

CREATE TABLE scorm_tracks (
    material_id    bigint NOT NULL REFERENCES materials (id) ON DELETE CASCADE,
    user_id        bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    status         text NOT NULL DEFAULT 'not attempted',
    score_raw      numeric,
    score_min      numeric,
    score_max      numeric,
    score_scaled   numeric,
    best_grade     numeric,
    total_time_sec integer NOT NULL DEFAULT 0,
    location       text NOT NULL DEFAULT '',
    suspend_data   text NOT NULL DEFAULT '',
    cmi            jsonb NOT NULL DEFAULT '{}',
    first_at       timestamptz NOT NULL DEFAULT now(),
    updated_at     timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (material_id, user_id)
);
CREATE INDEX scorm_tracks_user_idx ON scorm_tracks (user_id);
