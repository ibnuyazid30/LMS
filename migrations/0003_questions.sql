-- Fase 3: bank soal (kategori bertingkat per kelas, soal berversi, file soal)

CREATE TABLE question_categories (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    course_id   bigint NOT NULL REFERENCES courses (id) ON DELETE CASCADE,
    parent_id   bigint REFERENCES question_categories (id) ON DELETE CASCADE,
    name        text NOT NULL,
    info        text NOT NULL DEFAULT '',
    info_format text NOT NULL DEFAULT 'html',
    idnumber    text NOT NULL DEFAULT '',
    sort        integer NOT NULL DEFAULT 0,
    created_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX question_categories_course_parent_idx ON question_categories (course_id, parent_id);
-- Satu kategori teratas per kelas; kategori lain selalu di bawahnya.
CREATE UNIQUE INDEX question_categories_top_uq ON question_categories (course_id) WHERE parent_id IS NULL;

CREATE TABLE questions (
    id                 bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    category_id        bigint NOT NULL REFERENCES question_categories (id) ON DELETE CASCADE,
    current_version_id bigint,
    hidden             boolean NOT NULL DEFAULT false,
    created_by         bigint REFERENCES users (id) ON DELETE SET NULL,
    created_at         timestamptz NOT NULL DEFAULT now(),
    updated_at         timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX questions_category_idx ON questions (category_id);

CREATE TABLE question_versions (
    id                     bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    question_id            bigint NOT NULL REFERENCES questions (id) ON DELETE CASCADE,
    version                integer NOT NULL,
    qtype                  text NOT NULL CHECK (qtype IN ('multichoice', 'truefalse', 'shortanswer', 'numerical',
                                                          'matching', 'essay', 'description', 'cloze')),
    name                   text NOT NULL,
    questiontext           text NOT NULL DEFAULT '',
    questiontext_format    text NOT NULL DEFAULT 'html',
    generalfeedback        text NOT NULL DEFAULT '',
    generalfeedback_format text NOT NULL DEFAULT 'html',
    defaultgrade           numeric(12, 7) NOT NULL DEFAULT 1,
    penalty                numeric(12, 7) NOT NULL DEFAULT 0.3333333,
    idnumber               text NOT NULL DEFAULT '',
    data                   jsonb NOT NULL DEFAULT '{}',
    created_by             bigint REFERENCES users (id) ON DELETE SET NULL,
    created_at             timestamptz NOT NULL DEFAULT now(),
    UNIQUE (question_id, version)
);

ALTER TABLE questions ADD CONSTRAINT questions_current_version_fk
    FOREIGN KEY (current_version_id) REFERENCES question_versions (id) ON DELETE SET NULL;

CREATE TABLE question_files (
    question_version_id bigint NOT NULL REFERENCES question_versions (id) ON DELETE CASCADE,
    file_id             bigint NOT NULL REFERENCES files (id),
    filearea            text NOT NULL,
    filename            text NOT NULL,
    PRIMARY KEY (question_version_id, filearea, filename)
);
CREATE INDEX question_files_file_idx ON question_files (file_id);
