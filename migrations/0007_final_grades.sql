-- Nilai akhir berbobot: pengaturan per kelas, bobot per kolom buku nilai, dan kolom nilai manual.

CREATE TABLE grade_settings (
    course_id     bigint PRIMARY KEY REFERENCES courses (id) ON DELETE CASCADE,
    kkm           numeric NOT NULL DEFAULT 75 CHECK (kkm >= 0 AND kkm <= 100),
    empty_as_zero boolean NOT NULL DEFAULT false,
    show_final    boolean NOT NULL DEFAULT false,
    updated_at    timestamptz NOT NULL DEFAULT now()
);

-- Kolom tanpa baris di sini berbobot 1. item_type + item_id menunjuk kuis, materi SCORM, atau kolom manual.
CREATE TABLE grade_weights (
    course_id bigint NOT NULL REFERENCES courses (id) ON DELETE CASCADE,
    item_type text NOT NULL CHECK (item_type IN ('quiz', 'scorm', 'manual')),
    item_id   bigint NOT NULL,
    weight    numeric NOT NULL CHECK (weight >= 0 AND weight <= 1000),
    PRIMARY KEY (course_id, item_type, item_id)
);

CREATE TABLE manual_grade_items (
    id         bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    course_id  bigint NOT NULL REFERENCES courses (id) ON DELETE CASCADE,
    title      text NOT NULL,
    max_grade  numeric NOT NULL DEFAULT 100 CHECK (max_grade > 0 AND max_grade <= 1000),
    position   integer NOT NULL DEFAULT 0,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX manual_grade_items_course_idx ON manual_grade_items (course_id, position, id);

CREATE TABLE manual_grades (
    item_id    bigint NOT NULL REFERENCES manual_grade_items (id) ON DELETE CASCADE,
    user_id    bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    grade      numeric NOT NULL CHECK (grade >= 0),
    updated_by bigint REFERENCES users (id) ON DELETE SET NULL,
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (item_id, user_id)
);
