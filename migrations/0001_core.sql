-- Fase 1: pengguna, rombel, kelas, enrol, topik, job, audit, pengaturan

CREATE TABLE users (
    id                   bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    username             text NOT NULL,
    email                text,
    name                 text NOT NULL,
    password_hash        text NOT NULL,
    role                 text NOT NULL CHECK (role IN ('admin', 'teacher', 'student')),
    is_active            boolean NOT NULL DEFAULT true,
    must_change_password boolean NOT NULL DEFAULT false,
    last_login_at        timestamptz,
    created_at           timestamptz NOT NULL DEFAULT now(),
    updated_at           timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX users_username_uq ON users (username);
CREATE INDEX users_email_idx ON users (lower(email));
CREATE INDEX users_role_name_idx ON users (role, name);

-- Rombel (rombongan belajar), mis. "XI IPA 2"
CREATE TABLE cohorts (
    id            bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    code          text NOT NULL,
    name          text NOT NULL,
    academic_year text,
    created_at    timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX cohorts_code_uq ON cohorts (code);

CREATE TABLE cohort_members (
    cohort_id bigint NOT NULL REFERENCES cohorts (id) ON DELETE CASCADE,
    user_id   bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    PRIMARY KEY (cohort_id, user_id)
);
CREATE INDEX cohort_members_user_idx ON cohort_members (user_id);

-- Kelas = mata pelajaran per rombel (setara course di Moodle)
CREATE TABLE courses (
    id            bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    code          text NOT NULL,
    name          text NOT NULL,
    description   text NOT NULL DEFAULT '',
    academic_year text,
    archived_at   timestamptz,
    created_at    timestamptz NOT NULL DEFAULT now(),
    updated_at    timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX courses_code_uq ON courses (code);

CREATE TABLE course_members (
    course_id  bigint NOT NULL REFERENCES courses (id) ON DELETE CASCADE,
    user_id    bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    role       text NOT NULL CHECK (role IN ('teacher', 'student')),
    source     text NOT NULL DEFAULT 'manual' CHECK (source IN ('manual', 'csv', 'cohort')),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (course_id, user_id)
);
CREATE INDEX course_members_user_idx ON course_members (user_id);
CREATE INDEX course_members_course_role_idx ON course_members (course_id, role);

-- Rombel yang terhubung ke kelas: semua anggotanya di-enrol sebagai siswa
CREATE TABLE course_cohorts (
    course_id bigint NOT NULL REFERENCES courses (id) ON DELETE CASCADE,
    cohort_id bigint NOT NULL REFERENCES cohorts (id) ON DELETE CASCADE,
    PRIMARY KEY (course_id, cohort_id)
);
CREATE INDEX course_cohorts_cohort_idx ON course_cohorts (cohort_id);

-- Topik / pertemuan
CREATE TABLE sections (
    id         bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    course_id  bigint NOT NULL REFERENCES courses (id) ON DELETE CASCADE,
    title      text NOT NULL,
    summary    text NOT NULL DEFAULT '',
    position   integer NOT NULL DEFAULT 0,
    visible    boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX sections_course_pos_idx ON sections (course_id, position);

-- Background job (impor, konversi, dll). Antrean ada di Redis; tabel ini untuk status & laporan.
CREATE TABLE jobs (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    type        text NOT NULL,
    status      text NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'running', 'done', 'failed')),
    created_by  bigint REFERENCES users (id) ON DELETE SET NULL,
    payload     jsonb NOT NULL DEFAULT '{}',
    progress    integer NOT NULL DEFAULT 0,
    report      jsonb,
    error       text,
    created_at  timestamptz NOT NULL DEFAULT now(),
    started_at  timestamptz,
    finished_at timestamptz
);
CREATE INDEX jobs_created_by_idx ON jobs (created_by, created_at DESC);

CREATE TABLE audit_logs (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id     bigint REFERENCES users (id) ON DELETE SET NULL,
    action      text NOT NULL,
    entity_type text NOT NULL,
    entity_id   bigint,
    data        jsonb NOT NULL DEFAULT '{}',
    ip          text,
    created_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX audit_logs_entity_idx ON audit_logs (entity_type, entity_id);
CREATE INDEX audit_logs_created_idx ON audit_logs (created_at DESC);

CREATE TABLE settings (
    key        text PRIMARY KEY,
    value      jsonb NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now()
);
