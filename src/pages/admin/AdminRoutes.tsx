import { lazy } from "react";
import { Outlet, Route, Routes } from "react-router-dom";
import { AuthProvider } from "@/contexts/AuthContext";
import { ProtectedRoute } from "@/components/admin/ProtectedRoute";

const AdminLogin = lazy(() => import("./AdminLogin"));
const AdminForgotPassword = lazy(() => import("./AdminForgotPassword"));
const AdminResetPassword = lazy(() => import("./AdminResetPassword"));
const AdminDashboard = lazy(() => import("./AdminDashboard"));
const AdminChangePassword = lazy(() => import("./AdminChangePassword"));
const AdminProjects = lazy(() => import("./AdminProjects"));
const ProjectEditor = lazy(() => import("./ProjectEditor"));
const AdminServices = lazy(() => import("./AdminServices"));
const ServiceEditor = lazy(() => import("./ServiceEditor"));
const AdminBlogs = lazy(() => import("./AdminBlogs"));
const BlogEditor = lazy(() => import("./BlogEditor"));
const AdminLeads = lazy(() => import("./AdminLeads"));
const AdminMedia = lazy(() => import("./AdminMedia"));
const AdminSettings = lazy(() => import("./AdminSettings"));
const AdminActivity = lazy(() => import("./AdminActivity"));
const AdminAnalytics = lazy(() => import("./AdminAnalytics"));
const AdminSEO = lazy(() => import("./AdminSEO"));
const AdminAITools = lazy(() => import("./AdminAITools"));
const AdminProposals = lazy(() => import("./AdminProposals"));
const AdminHomepage = lazy(() => import("./AdminHomepage"));
const AdminClients = lazy(() => import("./AdminClients"));
const AdminClientUsers = lazy(() => import("./AdminClientUsers"));
const AdminInvoices = lazy(() => import("./AdminInvoices"));
const AdminTasks = lazy(() => import("./AdminTasks"));
const AdminAnnouncements = lazy(() => import("./AdminAnnouncements"));
const AdminExports = lazy(() => import("./AdminExports"));
const AdminPerformance = lazy(() => import("./AdminPerformance"));
const AdminFinance = lazy(() => import("./AdminFinance"));
const AdminCalendar = lazy(() => import("./AdminCalendar"));
const AdminChat = lazy(() => import("./AdminChat"));
const AdminInsights = lazy(() => import("./AdminInsights"));
const AdminAutomation = lazy(() => import("./AdminAutomation"));
const AdminTeam = lazy(() => import("./AdminTeam"));
const AdminBrands = lazy(() => import("./AdminBrands"));
const AdminTestimonials = lazy(() => import("./AdminTestimonials"));
const NotFound = lazy(() => import("../NotFound"));

const AdminRoutes = () => (
  <AuthProvider>
    <Routes>
      <Route path="login" element={<AdminLogin />} />
      <Route path="forgot-password" element={<AdminForgotPassword />} />
      <Route path="reset-password" element={<AdminResetPassword />} />
      <Route element={<ProtectedRoute><Outlet /></ProtectedRoute>}>
        <Route index element={<AdminDashboard />} />
        <Route path="dashboard" element={<AdminDashboard />} />
        <Route path="change-password" element={<AdminChangePassword />} />
        <Route path="projects" element={<AdminProjects />} />
        <Route path="projects/:id" element={<ProjectEditor />} />
        <Route path="services" element={<AdminServices />} />
        <Route path="services/:id" element={<ServiceEditor />} />
        <Route path="blogs" element={<AdminBlogs />} />
        <Route path="blogs/:id" element={<BlogEditor />} />
        <Route path="leads" element={<AdminLeads />} />
        <Route path="media" element={<AdminMedia />} />
        <Route path="settings" element={<AdminSettings />} />
        <Route path="activity" element={<AdminActivity />} />
        <Route path="analytics" element={<AdminAnalytics />} />
        <Route path="seo" element={<AdminSEO />} />
        <Route path="ai-tools" element={<AdminAITools />} />
        <Route path="proposals" element={<AdminProposals />} />
        <Route path="homepage" element={<AdminHomepage />} />
        <Route path="clients" element={<AdminClients />} />
        <Route path="client-users" element={<AdminClientUsers />} />
        <Route path="invoices" element={<AdminInvoices />} />
        <Route path="tasks" element={<AdminTasks />} />
        <Route path="announcements" element={<AdminAnnouncements />} />
        <Route path="exports" element={<AdminExports />} />
        <Route path="performance" element={<AdminPerformance />} />
        <Route path="finance" element={<AdminFinance />} />
        <Route path="calendar" element={<AdminCalendar />} />
        <Route path="chat" element={<AdminChat />} />
        <Route path="insights" element={<AdminInsights />} />
        <Route path="automation" element={<AdminAutomation />} />
        <Route path="team" element={<AdminTeam />} />
        <Route path="brands" element={<AdminBrands />} />
        <Route path="reviews" element={<AdminTestimonials />} />
      </Route>
      <Route path="*" element={<NotFound />} />
    </Routes>
  </AuthProvider>
);

export default AdminRoutes;
