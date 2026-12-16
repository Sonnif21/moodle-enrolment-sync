CREATE TABLE IF NOT EXISTS enrolments (
    email TEXT NOT NULL,
    course_code TEXT NOT NULL,
    first_name TEXT NOT NULL,
    last_name TEXT NOT NULL,
    role TEXT NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
    starts_at TIMESTAMPTZ NOT NULL,
    ends_at TIMESTAMPTZ NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('active', 'suspended')),
    source_updated_at TIMESTAMPTZ NOT NULL,
    notes TEXT,
    PRIMARY KEY (email, course_code),
    CHECK (ends_at >= starts_at)
);
