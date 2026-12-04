-- Run in the SQL Editor for the existing Aslenix Backend project.
-- Existing public payment links depend on the old invoice policy.
-- Review that impact before this transaction if links are in active use.
BEGIN;

CREATE OR REPLACE FUNCTION public.aslenix_public_portfolio()
RETURNS TABLE (
  id uuid,
  title text,
  short_description text,
  full_description text,
  cover_image text,
  gallery jsonb,
  category text,
  technologies text[],
  project_url text,
  client_name text,
  completion_date date
)
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = ''
AS $function$
  SELECT p.id, p.title, p.short_description, p.full_description,
         p.cover_image, p.gallery, p.category, p.technologies,
         p.project_url, p.client_name, p.completion_date
  FROM public.projects AS p
  WHERE p.featured IS TRUE
     OR EXISTS (
          SELECT 1
          FROM public.homepage_content AS home
          WHERE home.id = 1
            AND p.id = ANY (home.featured_project_ids)
        )
  ORDER BY p.display_order, p.created_at DESC;
$function$;

REVOKE ALL ON FUNCTION public.aslenix_public_portfolio() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION public.aslenix_public_portfolio() TO anon, authenticated;

DROP POLICY IF EXISTS "Projects publicly viewable" ON public.projects;
DROP POLICY IF EXISTS "Public view invoice by token" ON public.invoices;
DROP POLICY IF EXISTS "Public can insert pending tx" ON public.transactions;

ALTER POLICY "Self can insert own signup" ON public.client_users
  TO authenticated
  WITH CHECK (
    (SELECT auth.uid()) = user_id
    AND status = 'pending'
    AND client_id IS NULL
    AND approved_at IS NULL
  );

ALTER POLICY "Anyone can submit a testimonial." ON public.testimonials
  WITH CHECK (active IS FALSE);

COMMIT;
