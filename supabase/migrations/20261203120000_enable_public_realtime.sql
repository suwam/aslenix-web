-- Ensure all public-facing tables broadcast realtime updates to the main website
DO $$
DECLARE
  t TEXT;
  public_tables TEXT[] := ARRAY[
    'homepage_content',
    'site_settings',
    'brands',
    'testimonials',
    'services',
    'projects',
    'blogs',
    'team_members',
    'announcements',
    'seo_meta',
    'leads'
  ];
BEGIN
  FOREACH t IN ARRAY public_tables LOOP
    BEGIN
      EXECUTE format('ALTER PUBLICATION supabase_realtime ADD TABLE public.%I', t);
    EXCEPTION
      WHEN duplicate_object THEN NULL;
      WHEN undefined_table THEN NULL;
    END;
  END LOOP;
END $$;
