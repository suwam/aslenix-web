import { createClient } from "https://esm.sh/@supabase/supabase-js@2.45.0";

const corsHeaders = {
  "Access-Control-Allow-Origin": "*",
  "Access-Control-Allow-Headers":
    "authorization, x-client-info, apikey, content-type, x-supabase-client-platform, x-supabase-client-platform-version, x-supabase-client-runtime, x-supabase-client-runtime-version",
};

const DEFAULT_ADMIN_EMAIL = "info.aslenix.np@gmail.com";

const escapeHtml = (value: string) =>
  value
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;")
    .replace(/'/g, "&#39;");

Deno.serve(async (req) => {
  if (req.method === "OPTIONS") {
    return new Response(null, { headers: corsHeaders });
  }

  try {
    const body = await req.json();
    const name = typeof body?.name === "string" ? body.name.trim() : "";
    const email = typeof body?.email === "string" ? body.email.trim() : "";
    const phone = typeof body?.phone === "string" ? body.phone.trim() : "";
    const message = typeof body?.message === "string" ? body.message.trim() : "";

    if (!name || !email || !message) {
      return new Response(
        JSON.stringify({ error: "Name, email, and message are required." }),
        { status: 400, headers: { ...corsHeaders, "Content-Type": "application/json" } },
      );
    }

    const supabaseUrl = Deno.env.get("SUPABASE_URL");
    const serviceRoleKey = Deno.env.get("SUPABASE_SERVICE_ROLE_KEY");

    let recipientEmail = Deno.env.get("CONTACT_TO_EMAIL")?.trim() || DEFAULT_ADMIN_EMAIL;
    let companyName = "ASLENIX";
    let supabase: ReturnType<typeof createClient> | null = null;

    if (supabaseUrl && serviceRoleKey) {
      supabase = createClient(supabaseUrl, serviceRoleKey);
      const { data: settings } = await supabase
        .from("site_settings")
        .select("email, company_name")
        .eq("id", 1)
        .maybeSingle();

      if (settings?.email?.trim()) {
        recipientEmail = settings.email.trim();
      }
      if (settings?.company_name?.trim()) {
        companyName = settings.company_name.trim();
      }
    }

    const subject = `New Contact Message from ${name} — ${companyName}`;
    const textBody = [
      `New message received from ${companyName} website:`,
      "",
      `Name: ${name}`,
      `Email: ${email}`,
      `Phone: ${phone || "Not provided"}`,
      "",
      "Message:",
      message,
    ].join("\n");

    const htmlBody = `
      <div style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 600px; margin: 0 auto; padding: 24px; background: #f8fafc; color: #0f172a;">
        <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 28px;">
          <div style="font-size: 11px; font-weight: 700; letter-spacing: 0.14em; text-transform: uppercase; color: #64748b; margin-bottom: 8px;">
            ${escapeHtml(companyName)} · New Website Inquiry
          </div>
          <h2 style="margin: 0 0 20px; font-size: 22px; color: #0f172a;">
            New message from ${escapeHtml(name)}
          </h2>
          <table style="width: 100%; border-collapse: collapse; margin-bottom: 20px; font-size: 14px;">
            <tr>
              <td style="padding: 8px 0; color: #64748b; width: 90px;"><strong>Name</strong></td>
              <td style="padding: 8px 0; color: #0f172a;">${escapeHtml(name)}</td>
            </tr>
            <tr>
              <td style="padding: 8px 0; color: #64748b;"><strong>Email</strong></td>
              <td style="padding: 8px 0;"><a href="mailto:${escapeHtml(email)}" style="color: #2563eb;">${escapeHtml(email)}</a></td>
            </tr>
            <tr>
              <td style="padding: 8px 0; color: #64748b;"><strong>Phone</strong></td>
              <td style="padding: 8px 0; color: #0f172a;">${escapeHtml(phone || "Not provided")}</td>
            </tr>
          </table>
          <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px;">
            <div style="font-size: 12px; font-weight: 600; color: #64748b; margin-bottom: 8px;">Message</div>
            <div style="font-size: 14px; line-height: 1.6; color: #0f172a; white-space: pre-wrap;">${escapeHtml(message)}</div>
          </div>
        </div>
      </div>
    `;

    const resendKey = Deno.env.get("RESEND_API_KEY")?.trim();
    const gmailUser = Deno.env.get("GMAIL_USER")?.trim();
    const gmailAppPassword = Deno.env.get("GMAIL_APP_PASSWORD")?.trim();

    let deliveryProvider = "none";

    if (resendKey) {
      const fromEmail =
        Deno.env.get("RESEND_FROM_EMAIL")?.trim() || `${companyName} <onboarding@resend.dev>`;

      const res = await fetch("https://api.resend.com/emails", {
        method: "POST",
        headers: {
          Authorization: `Bearer ${resendKey}`,
          "Content-Type": "application/json",
        },
        body: JSON.stringify({
          from: fromEmail,
          to: [recipientEmail],
          reply_to: email,
          subject,
          text: textBody,
          html: htmlBody,
        }),
      });

      if (!res.ok) {
        const errText = await res.text();
        throw new Error(`Resend error (${res.status}): ${errText}`);
      }
      deliveryProvider = "resend";
    } else if (gmailUser && gmailAppPassword) {
      const nodemailer = await import("npm:nodemailer@6.9.16");
      const transporter = nodemailer.default.createTransport({
        service: "gmail",
        auth: {
          user: gmailUser,
          pass: gmailAppPassword,
        },
      });
      await transporter.sendMail({
        from: `${companyName} <${gmailUser}>`,
        to: recipientEmail,
        replyTo: email,
        subject,
        text: textBody,
        html: htmlBody,
      });
      deliveryProvider = "gmail_smtp";
    } else {
      if (supabase) {
        await supabase.from("automation_logs").insert({
          workflow: "lead.email_notification",
          status: "skipped",
          payload: {
            reason: "Missing RESEND_API_KEY or GMAIL_USER/GMAIL_APP_PASSWORD secret",
            recipient: recipientEmail,
            sender_email: email,
          },
        });
      }

      return new Response(
        JSON.stringify({
          sent: false,
          skipped: true,
          message: "Email secret not configured yet (RESEND_API_KEY or GMAIL_USER/GMAIL_APP_PASSWORD).",
        }),
        { status: 200, headers: { ...corsHeaders, "Content-Type": "application/json" } },
      );
    }

    if (supabase) {
      await supabase.from("automation_logs").insert({
        workflow: "lead.email_notification",
        status: "success",
        payload: {
          provider: deliveryProvider,
          recipient: recipientEmail,
          sender_email: email,
          sender_name: name,
        },
      });
    }

    return new Response(
      JSON.stringify({ sent: true, provider: deliveryProvider, recipient: recipientEmail }),
      { status: 200, headers: { ...corsHeaders, "Content-Type": "application/json" } },
    );
  } catch (error) {
    return new Response(
      JSON.stringify({ error: error instanceof Error ? error.message : "Failed to send email" }),
      { status: 500, headers: { ...corsHeaders, "Content-Type": "application/json" } },
    );
  }
});
