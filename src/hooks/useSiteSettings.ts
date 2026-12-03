import { useSupabaseRealtime } from "@/hooks/useSupabaseRealtime";
import { supabase } from "@/integrations/supabase/client";

export const DEFAULT_SITE_EMAIL = "info.aslenix.np@gmail.com";
export const DEFAULT_SITE_PHONE = "+977 9709043147";
export const DEFAULT_SITE_WEBSITE = "www.aslenix.tech";
export const DEFAULT_SITE_ADDRESS = "Buddhanagar, Kathmandu";

export type SiteSettingsData = {
  company_name?: string | null;
  logo_url?: string | null;
  email?: string | null;
  phone?: string | null;
  website?: string | null;
  address?: string | null;
  social_links?: Record<string, string> | null;
  footer_text?: string | null;
};

/** Ensure external links have a protocol prefix before rendering in anchors. */
export const normalizeExternalUrl = (url?: string | null) => {
  const trimmed = url?.trim();
  if (!trimmed) return "";
  if (/^(https?:|mailto:|tel:)/i.test(trimmed)) return trimmed;
  return `https://${trimmed}`;
};

/** Subscribe to public site_settings row (id = 1) with safe fallback defaults. */
export function useSiteSettings() {
  const settings = useSupabaseRealtime<SiteSettingsData | null>(
    async () => {
      const { data } = await supabase
        .from("site_settings")
        .select("company_name, logo_url, email, phone, website, address, social_links, footer_text")
        .eq("id", 1)
        .maybeSingle();
      return (data as SiteSettingsData | null) ?? null;
    },
    ["site_settings"],
    [],
  );

  const socialLinks =
    settings?.social_links && typeof settings.social_links === "object" && !Array.isArray(settings.social_links)
      ? (settings.social_links as Record<string, string>)
      : {};

  const email = settings?.email?.trim() || DEFAULT_SITE_EMAIL;
  const phone = settings?.phone?.trim() || DEFAULT_SITE_PHONE;
  const website = settings?.website?.trim() || DEFAULT_SITE_WEBSITE;
  const address = settings?.address?.trim() || DEFAULT_SITE_ADDRESS;

  return {
    settings,
    email,
    emailHref: `mailto:${email}`,
    phone,
    phoneHref: `tel:${phone.replace(/[^\d+]/g, "")}`,
    website,
    websiteHref: normalizeExternalUrl(website),
    address,
    hasCustomAddress: Boolean(settings?.address?.trim()),
    socialLinks,
  };
}
