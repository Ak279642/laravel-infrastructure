CREATE DATABASE infrastructure_events_ci;
CREATE DATABASE infrastructure;
CREATE DATABASE infrastructure_reference_ci;
CREATE ROLE ci_reference LOGIN PASSWORD 'ci_reference_password';
\connect infrastructure_events_ci
CREATE SCHEMA secondary;
\connect infrastructure_reference_ci
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
CREATE TABLE public.reference_records (id BIGINT PRIMARY KEY, label VARCHAR(100) NOT NULL);
INSERT INTO public.reference_records VALUES (1, 'reference');
GRANT CONNECT ON DATABASE infrastructure_reference_ci TO ci_reference;
GRANT USAGE ON SCHEMA public TO ci_reference;
GRANT SELECT ON public.reference_records TO ci_reference;
