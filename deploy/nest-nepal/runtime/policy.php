<?php
declare(strict_types=1);

const ASLENIX_TABLES = [
    'activity_logs', 'announcements', 'automation_logs', 'blogs', 'brands',
    'client_users', 'clients', 'conversations', 'error_logs', 'homepage_content',
    'invoice_items', 'invoices', 'leads', 'media_library', 'meetings', 'messages',
    'projects', 'seo_meta', 'services', 'site_settings', 'tasks', 'team_members',
    'testimonials', 'transactions',
];

// The public response includes only fields that the website displays or uses to sort.
const PUBLIC_COLUMNS = [
    'announcements' => ['id','message','type','link','link_text','poster_url','dismissible','active','created_at'],
    'blogs' => ['id','title','excerpt','category','published_at','featured_image','published'],
    'brands' => ['id','name','logo_url','website_url','active','display_order'],
    'homepage_content' => ['id','hero_title','hero_subtitle','hero_cta_primary_text','hero_cta_primary_link','hero_cta_secondary_text','hero_cta_secondary_link','featured_service_ids','featured_project_ids','hero_slides'],
    'services' => ['id','title','slug','icon','short_description','full_description','deliverables','phases','technologies','faqs','cta_text','cta_link','active','display_order'],
    'site_settings' => ['id','company_name','logo_url','email','phone','website','address','social_links','footer_text'],
    'team_members' => ['id','name','role','bio','photo_url','image_url','avatar_url','linkedin_url','github_url','website_url','social_links','active','position'],
    'testimonials' => ['id','quote','name','role','rating','active','display_order','created_at'],
];

const PORTFOLIO_COLUMNS = [
    'id','title','short_description','full_description','cover_image','gallery',
    'category','technologies','project_url','client_name','completion_date',
];

const ADMIN_WRITES = [
    'activity_logs' => ['POST'],
    'announcements' => ['POST','PATCH','DELETE'],
    'blogs' => ['POST','PATCH','DELETE'],
    'brands' => ['POST','PATCH','DELETE'],
    'client_users' => ['PATCH'],
    'clients' => ['POST','PATCH','DELETE'],
    'conversations' => ['PATCH'],
    'error_logs' => ['DELETE'],
    'homepage_content' => ['POST'],
    'invoice_items' => ['POST','DELETE'],
    'invoices' => ['POST','PATCH','DELETE'],
    'leads' => ['PATCH','DELETE'],
    'meetings' => ['POST','PATCH','DELETE'],
    'messages' => ['POST'],
    'projects' => ['POST','PATCH','DELETE'],
    'seo_meta' => ['POST','PATCH','DELETE'],
    'services' => ['POST','PATCH','DELETE'],
    'site_settings' => ['POST'],
    'tasks' => ['POST','PATCH','DELETE'],
    'team_members' => ['POST','PATCH','DELETE'],
    'testimonials' => ['POST','PATCH','DELETE'],
];

const EMBEDDED_RELATIONS = [
    'clients' => ['projects' => ['id', 'client_id', true]],
    'client_users' => ['clients' => ['client_id', 'id', false]],
    'conversations' => ['clients' => ['client_id', 'id', false]],
    'invoices' => ['clients' => ['client_id', 'id', false]],
    'meetings' => ['clients' => ['client_id', 'id', false]],
];
