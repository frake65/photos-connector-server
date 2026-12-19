#!/bin/sh
set -eu
ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
PROJECT=apc-nc35-integration
COMPOSE_FILE="$ROOT/tests/integration/compose.yaml"
APC_IT_APP_DIR="${APC_IT_APP_DIR:-${TMPDIR:-/tmp}/apc-nc35-integration-$(id -u)/stage/apple_photos_connector}"
export APC_IT_APP_DIR

docker compose --project-name "$PROJECT" -f "$COMPOSE_FILE" exec -T db \
    psql -v ON_ERROR_STOP=1 -U nextcloud -d nextcloud <<'SQL'
DO $$
DECLARE
    expected text[] := ARRAY['oc_apc_scan_profiles','oc_apc_scan_jobs','oc_apc_scan_results','oc_apc_scan_seen','oc_apc_external_files','oc_apc_metadata_catalog','oc_apc_catalog_seen','oc_apc_catalog_jobs'];
    expected_table text;
BEGIN
    FOREACH expected_table IN ARRAY expected LOOP
        IF to_regclass(expected_table) IS NULL THEN
            RAISE EXCEPTION 'Missing Connector table: %', expected_table;
        END IF;
    END LOOP;
    IF NOT EXISTS (SELECT 1 FROM pg_indexes WHERE tablename='oc_apc_external_files' AND indexdef ILIKE '%UNIQUE%user_id, file_id, path_key%') THEN
        RAISE EXCEPTION 'External-file user/file/path unique index is missing';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_indexes WHERE tablename='oc_apc_external_files' AND indexdef ILIKE '%user_id, sha256, bytes%') THEN
        RAISE EXCEPTION 'External-file hash lookup index is missing';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_indexes WHERE tablename='oc_apc_assets' AND indexdef ILIKE '%user_id, nextcloud_file_id%') THEN
        RAISE EXCEPTION 'Asset-to-file lookup index is missing';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_indexes WHERE tablename='oc_apc_scan_results' AND indexdef ILIKE '%UNIQUE%scan_id, category, group_key%') THEN
        RAISE EXCEPTION 'Scan result unique index is missing';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_indexes WHERE tablename='oc_apc_metadata_catalog' AND indexdef ILIKE '%UNIQUE%user_id, scope_folder_id, file_id%') THEN
        RAISE EXCEPTION 'Metadata catalog scope/file unique index is missing';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_indexes WHERE tablename='oc_apc_catalog_jobs' AND indexdef ILIKE '%UNIQUE%user_id, folder_id, active_key%') THEN
        RAISE EXCEPTION 'Metadata catalog active-scope unique index is missing';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_indexes WHERE tablename='oc_apc_catalog_jobs' AND indexdef ILIKE '%state, lease_until%') THEN
        RAISE EXCEPTION 'Metadata catalog lease index is missing';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='oc_apc_scan_seen'::regclass
                   AND contype='p' AND pg_get_constraintdef(oid) ILIKE '%scan_id, user_id, file_id%') THEN
        RAISE EXCEPTION 'Scan seen primary key is missing';
    END IF;
    IF EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid IN
       ('oc_apc_scan_profiles'::regclass,'oc_apc_scan_jobs'::regclass,'oc_apc_scan_results'::regclass,'oc_apc_scan_seen'::regclass)
       AND contype='f') THEN
        RAISE EXCEPTION 'Unexpected foreign key in additive scan tables';
    END IF;
    IF COALESCE((SELECT is_nullable FROM information_schema.columns WHERE table_name='oc_apc_external_files' AND column_name='sha256'), 'NO') <> 'YES'
       OR COALESCE((SELECT is_nullable FROM information_schema.columns WHERE table_name='oc_apc_external_files' AND column_name='metadata_json'), 'NO') <> 'YES'
       OR COALESCE((SELECT is_nullable FROM information_schema.columns WHERE table_name='oc_apc_scan_jobs' AND column_name='lease_until'), 'NO') <> 'YES'
       OR COALESCE((SELECT is_nullable FROM information_schema.columns WHERE table_name='oc_apc_scan_jobs' AND column_name='error_code'), 'NO') <> 'YES'
       OR COALESCE((SELECT is_nullable FROM information_schema.columns WHERE table_name='oc_apc_scan_jobs' AND column_name='completed_at'), 'NO') <> 'YES' THEN
        RAISE EXCEPTION 'Expected nullable cache or scan-job fields are NOT NULL';
    END IF;
    IF COALESCE((SELECT data_type FROM information_schema.columns WHERE table_name='oc_apc_scan_jobs' AND column_name='attempts'), '') <> 'integer'
       OR COALESCE((SELECT character_maximum_length FROM information_schema.columns WHERE table_name='oc_apc_scan_results' AND column_name='group_key'), 0) <> 64 THEN
        RAISE EXCEPTION 'Unexpected PostgreSQL type or length in scan schema';
    END IF;
END $$;

SELECT tablename,indexname,indexdef
FROM pg_indexes
WHERE tablename IN ('oc_apc_scan_profiles','oc_apc_scan_jobs','oc_apc_scan_results','oc_apc_scan_seen','oc_apc_external_files','oc_apc_metadata_catalog','oc_apc_catalog_seen','oc_apc_catalog_jobs')
ORDER BY tablename,indexname;
SQL
