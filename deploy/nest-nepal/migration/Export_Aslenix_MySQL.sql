-- Run in the Aslenix Backend Supabase SQL Editor.
-- Export the result as CSV and keep the file private.
WITH exported(table_name, records) AS (
  VALUES
    ('activity_logs', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.activity_logs AS row_data)),
    ('announcements', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.announcements AS row_data)),
    ('automation_logs', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.automation_logs AS row_data)),
    ('blogs', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.blogs AS row_data)),
    ('brands', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.brands AS row_data)),
    ('client_users', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.client_users AS row_data)),
    ('clients', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.clients AS row_data)),
    ('conversations', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.conversations AS row_data)),
    ('error_logs', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.error_logs AS row_data)),
    ('homepage_content', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.homepage_content AS row_data)),
    ('invoice_items', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.invoice_items AS row_data)),
    ('invoices', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.invoices AS row_data)),
    ('leads', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.leads AS row_data)),
    ('media_library', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.media_library AS row_data)),
    ('meetings', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.meetings AS row_data)),
    ('messages', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.messages AS row_data)),
    ('projects', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.projects AS row_data)),
    ('seo_meta', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.seo_meta AS row_data)),
    ('services', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.services AS row_data)),
    ('site_settings', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.site_settings AS row_data)),
    ('tasks', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.tasks AS row_data)),
    ('team_members', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.team_members AS row_data)),
    ('testimonials', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.testimonials AS row_data)),
    ('transactions', (SELECT COALESCE(jsonb_agg(to_jsonb(row_data)), '[]'::jsonb) FROM public.transactions AS row_data))
),
columns AS (
  SELECT c.table_name,
    jsonb_agg(jsonb_build_object(
      'name', c.column_name,
      'type', CASE WHEN c.data_type = 'USER-DEFINED' AND t.typtype = 'e' THEN 'enum' ELSE c.data_type END,
      'nullable', c.is_nullable = 'YES',
      'length', c.character_maximum_length,
      'precision', c.numeric_precision,
      'scale', c.numeric_scale,
      'default', c.column_default,
      'identity', c.is_identity = 'YES',
      'enum_values', (SELECT jsonb_agg(e.enumlabel ORDER BY e.enumsortorder) FROM pg_enum e WHERE e.enumtypid = t.oid)
    ) ORDER BY c.ordinal_position) AS fields
  FROM information_schema.columns c
  JOIN exported x ON x.table_name = c.table_name
  LEFT JOIN pg_namespace n ON n.nspname = c.udt_schema
  LEFT JOIN pg_type t ON t.typnamespace = n.oid AND t.typname = c.udt_name
  WHERE c.table_schema = 'public'
  GROUP BY c.table_name
),
relations AS (
  SELECT child.relname AS table_name, k.contype,
    (SELECT jsonb_agg(a.attname ORDER BY i.n)
     FROM unnest(k.conkey) WITH ORDINALITY i(attnum, n)
     JOIN pg_attribute a ON a.attrelid = k.conrelid AND a.attnum = i.attnum) AS fields,
    parent.relname AS parent_name,
    (SELECT jsonb_agg(a.attname ORDER BY i.n)
     FROM unnest(k.confkey) WITH ORDINALITY i(attnum, n)
     JOIN pg_attribute a ON a.attrelid = k.confrelid AND a.attnum = i.attnum) AS parent_fields,
    k.confdeltype AS on_delete,
    k.confupdtype AS on_update
  FROM pg_constraint k
  JOIN pg_class child ON child.oid = k.conrelid
  JOIN pg_namespace n ON child.relnamespace = n.oid AND n.nspname = 'public'
  JOIN exported x ON x.table_name = child.relname
  LEFT JOIN pg_class parent ON parent.oid = k.confrelid
  LEFT JOIN pg_namespace pn ON pn.oid = parent.relnamespace
  WHERE k.contype IN ('p', 'u') OR (
    k.contype = 'f' AND pn.nspname = 'public'
    AND parent.relname IN (SELECT table_name FROM exported)
  )
)
SELECT jsonb_build_object(
  'format', 'aslenix-mysql-v1',
  'exported_at', now(),
  'tables', jsonb_object_agg(x.table_name, jsonb_build_object(
    'columns', c.fields,
    'primary', (SELECT fields FROM relations WHERE table_name = x.table_name AND contype = 'p'),
    'unique', COALESCE((SELECT jsonb_agg(fields ORDER BY fields::text) FROM relations WHERE table_name = x.table_name AND contype = 'u'), '[]'::jsonb),
    'foreign', COALESCE((SELECT jsonb_agg(jsonb_build_object('fields', fields, 'table', parent_name,
        'reference', parent_fields, 'on_delete', on_delete, 'on_update', on_update) ORDER BY parent_name, fields::text)
      FROM relations WHERE table_name = x.table_name AND contype = 'f'), '[]'::jsonb),
    'rows', x.records
  ))
) AS aslenix_export
FROM exported x JOIN columns c ON c.table_name = x.table_name;
