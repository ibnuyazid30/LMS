-- Fase 2: file, materi, dan item kelas (urutan materi/kuis di dalam topik)

CREATE TABLE files (
    id            bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    storage_key   text NOT NULL,
    sha256        text,
    mime          text NOT NULL,
    size          bigint NOT NULL,
    original_name text NOT NULL,
    created_by    bigint REFERENCES users (id) ON DELETE SET NULL,
    created_at    timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX files_storage_key_uq ON files (storage_key);

CREATE TABLE materials (
    id                bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    course_id         bigint NOT NULL REFERENCES courses (id) ON DELETE CASCADE,
    title             text NOT NULL,
    description       text NOT NULL DEFAULT '',
    kind              text NOT NULL CHECK (kind IN ('html', 'document')),
    file_id           bigint REFERENCES files (id) ON DELETE SET NULL,
    preview_file_id   bigint REFERENCES files (id) ON DELETE SET NULL,
    html_dir          text,
    html_entry        text,
    conversion_status text NOT NULL DEFAULT 'none'
        CHECK (conversion_status IN ('none', 'pending', 'done', 'failed', 'unavailable')),
    created_by        bigint REFERENCES users (id) ON DELETE SET NULL,
    created_at        timestamptz NOT NULL DEFAULT now(),
    updated_at        timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX materials_course_idx ON materials (course_id);

CREATE TABLE course_items (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    course_id   bigint NOT NULL REFERENCES courses (id) ON DELETE CASCADE,
    section_id  bigint NOT NULL REFERENCES sections (id) ON DELETE CASCADE,
    kind        text NOT NULL CHECK (kind IN ('material', 'quiz')),
    material_id bigint REFERENCES materials (id) ON DELETE CASCADE,
    quiz_id     bigint,
    position    integer NOT NULL DEFAULT 0,
    visible     boolean NOT NULL DEFAULT true,
    created_at  timestamptz NOT NULL DEFAULT now(),
    CHECK ((kind = 'material' AND material_id IS NOT NULL) OR (kind = 'quiz' AND quiz_id IS NOT NULL))
);
CREATE INDEX course_items_section_pos_idx ON course_items (section_id, position);
CREATE INDEX course_items_course_idx ON course_items (course_id);
CREATE UNIQUE INDEX course_items_material_uq ON course_items (material_id) WHERE material_id IS NOT NULL;
