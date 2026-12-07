-- Fase 4: kuis, susunan soal, percobaan (attempt), jawaban, peristiwa, nilai kuis

CREATE TABLE quizzes (
    id                bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    course_id         bigint NOT NULL REFERENCES courses (id) ON DELETE CASCADE,
    title             text NOT NULL,
    intro             text NOT NULL DEFAULT '',
    time_open         timestamptz,
    time_close        timestamptz,
    time_limit_sec    integer,
    attempts_allowed  integer NOT NULL DEFAULT 0,               -- 0 = tak terbatas
    grade_method      text NOT NULL DEFAULT 'highest' CHECK (grade_method IN ('highest', 'average', 'first', 'last')),
    shuffle_questions boolean NOT NULL DEFAULT false,
    shuffle_answers   boolean NOT NULL DEFAULT true,
    questions_per_page integer NOT NULL DEFAULT 1,              -- 0 = semua soal di satu halaman
    review_options    jsonb NOT NULL DEFAULT '{}',
    max_grade         numeric(12, 5) NOT NULL DEFAULT 100,
    password_hash     text,
    ip_subnets        text NOT NULL DEFAULT '',
    tab_policy        text NOT NULL DEFAULT 'log' CHECK (tab_policy IN ('off', 'log', 'warn', 'autosubmit')),
    tab_limit         integer NOT NULL DEFAULT 3,
    version           integer NOT NULL DEFAULT 1,
    created_by        bigint REFERENCES users (id) ON DELETE SET NULL,
    created_at        timestamptz NOT NULL DEFAULT now(),
    updated_at        timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX quizzes_course_idx ON quizzes (course_id);

-- Satu slot = satu soal di kuis: soal tertentu, atau satu soal acak dari kategori.
CREATE TABLE quiz_slots (
    id                 bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    quiz_id            bigint NOT NULL REFERENCES quizzes (id) ON DELETE CASCADE,
    position           integer NOT NULL,
    maxmark            numeric(12, 7) NOT NULL DEFAULT 1,
    question_id        bigint REFERENCES questions (id),
    random_category_id bigint REFERENCES question_categories (id),
    random_include_sub boolean NOT NULL DEFAULT false,
    CHECK (question_id IS NOT NULL OR random_category_id IS NOT NULL)
);
CREATE INDEX quiz_slots_quiz_pos_idx ON quiz_slots (quiz_id, position);
CREATE INDEX quiz_slots_question_idx ON quiz_slots (question_id);
CREATE INDEX quiz_slots_category_idx ON quiz_slots (random_category_id);

CREATE TABLE quiz_attempts (
    id                   bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    quiz_id              bigint NOT NULL REFERENCES quizzes (id) ON DELETE CASCADE,
    user_id              bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    attempt_no           integer NOT NULL,
    status               text NOT NULL DEFAULT 'in_progress' CHECK (status IN ('in_progress', 'submitted', 'graded')),
    started_at           timestamptz NOT NULL DEFAULT now(),
    deadline_at          timestamptz,
    submitted_at         timestamptz,
    layout               jsonb NOT NULL DEFAULT '[]',
    question_version_ids bigint[] NOT NULL DEFAULT '{}',
    max_sumgrades        numeric(12, 7) NOT NULL DEFAULT 0,
    sumgrades            numeric(12, 7),
    needs_grading        boolean NOT NULL DEFAULT false,
    tab_violations       integer NOT NULL DEFAULT 0,
    UNIQUE (quiz_id, user_id, attempt_no)
);
-- Paling banyak satu attempt berjalan per siswa per kuis (melindungi dari klik "Mulai" ganda).
CREATE UNIQUE INDEX quiz_attempts_one_open_uq ON quiz_attempts (quiz_id, user_id) WHERE status = 'in_progress';
CREATE INDEX quiz_attempts_deadline_idx ON quiz_attempts (deadline_at) WHERE status = 'in_progress';
CREATE INDEX quiz_attempts_user_idx ON quiz_attempts (user_id);
CREATE INDEX quiz_attempts_versions_gin ON quiz_attempts USING gin (question_version_ids);

CREATE TABLE attempt_answers (
    attempt_id bigint NOT NULL REFERENCES quiz_attempts (id) ON DELETE CASCADE,
    slot       integer NOT NULL,
    response   jsonb NOT NULL DEFAULT '{}',
    seq        bigint NOT NULL DEFAULT 0,
    saved_at   timestamptz NOT NULL DEFAULT now(),
    fraction   numeric(12, 7),
    mark       numeric(12, 7),
    comment    text NOT NULL DEFAULT '',
    graded_by  bigint REFERENCES users (id) ON DELETE SET NULL,
    graded_at  timestamptz,
    PRIMARY KEY (attempt_id, slot)
);

CREATE TABLE attempt_events (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    attempt_id  bigint NOT NULL REFERENCES quiz_attempts (id) ON DELETE CASCADE,
    kind        text NOT NULL,
    occurred_at timestamptz NOT NULL DEFAULT now(),
    data        jsonb NOT NULL DEFAULT '{}'
);
CREATE INDEX attempt_events_attempt_idx ON attempt_events (attempt_id);

CREATE TABLE quiz_grades (
    quiz_id    bigint NOT NULL REFERENCES quizzes (id) ON DELETE CASCADE,
    user_id    bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    grade      numeric(12, 5) NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (quiz_id, user_id)
);

ALTER TABLE course_items ADD CONSTRAINT course_items_quiz_fk FOREIGN KEY (quiz_id) REFERENCES quizzes (id) ON DELETE CASCADE;
CREATE UNIQUE INDEX course_items_quiz_uq ON course_items (quiz_id) WHERE quiz_id IS NOT NULL;
