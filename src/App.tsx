import WorkflowWorkspace from './pages/WorkflowWorkspace';
import {lazy,Suspense} from 'react';
import {PasswordRecovery} from './components/workspace/AccountSecurity';
import { Toaster } from "@/components/ui/toaster";
import { Toaster as Sonner } from "@/components/ui/sonner";
import { TooltipProvider } from "@/components/ui/tooltip";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { HashRouter, Routes, Route } from "react-router-dom";
import { CurrencyProvider } from "@/contexts/CurrencyContext";
import { SystemSettingsProvider } from "@/contexts/SystemSettingsContext";
import { AuthProvider } from "@/contexts/AuthContext";
import CRMLayout from "./components/layout/CRMLayout";
import Dashboard from "./pages/Dashboard";
import DealsPage from "./pages/DealsPage";
import DealDetailPage from "./pages/DealDetailPage";
import Clients from "./pages/Clients";
import ClientDetails from "./pages/ClientDetails";
import Expos from "./pages/Expos";
import ExpoDetail from "./pages/ExpoDetail";
import FinancePage from "./pages/FinancePage";
const AccountingPage = lazy(() => import('./pages/AccountingPage'));
const Invoices = lazy(() => import('./pages/Invoices'));
import Booths from "./pages/BoothsPage";
import BoothDetail from "./pages/BoothDetail";
import TasksPage from "./pages/TasksPage";
import CommissionsPage from "./pages/CommissionsPage";
import UsersPage from "./pages/UsersPage";
import Sponsorship from "./pages/Sponsorship";
import Exhibitors from "./pages/Exhibitors";
import Payments from "./pages/Payments";
import ProposalSystem from "./pages/ProposalSystem";
import Meetings from "./pages/Meetings";
import HR from "./pages/HR";
import Documents from "./pages/Documents";
import Index from "./pages/Index";
import NotFound from "./pages/NotFound";
import {ChatPage, AnalyticsPage, AdvancedPage, NotificationsPage, SettingsPage, DiagnosticsPage, DesignPage, DeleteShowcasePage, ProfilePage, SearchPage, HelpPage} from './pages/WorkspacePages';

const B2BWorkspace=lazy(()=>import('./pages/B2BWorkspace'));
const RegistrationWorkspace=lazy(()=>import("./pages/RegistrationWorkspace"));
const RegistrationControls=lazy(()=>import("./pages/RegistrationControls"));
const queryClient = new QueryClient();
const WebsiteManagement=lazy(()=>import('./pages/WebsiteManagement'));

const App = () => (
  <QueryClientProvider client={queryClient}>
    <SystemSettingsProvider>
      <AuthProvider>
        <CurrencyProvider>
      <TooltipProvider>
        <Toaster />
        <Sonner />
        <HashRouter>
        <Routes>
          <Route path="/reset-password" element={<PasswordRecovery/>}/><Route path="/login" element={<Index />} />
          <Route path="/" element={<CRMLayout />}>
            <Route index element={<Dashboard />} />
            <Route path="b2b/:section?" element={<Suspense fallback={<p>Loading…</p>}><B2BWorkspace/></Suspense>}/>
          <Route path="website/:section?" element={<Suspense fallback={<p role="status" className="p-6 text-muted-foreground">Loading website management…</p>}><WebsiteManagement/></Suspense>}/>
            <Route path="submissions" element={<Suspense fallback={<p>Loading…</p>}><RegistrationWorkspace key="submissions" family="submissions"/></Suspense>}/>
<Route path="buyers" element={<Suspense fallback={<p>Loading…</p>}><RegistrationWorkspace key="buyers" family="buyers"/></Suspense>}/>
<Route path="visitors" element={<Suspense fallback={<p>Loading…</p>}><RegistrationWorkspace key="visitors" family="visitors"/></Suspense>}/>
            <Route path="registration-controls" element={<Suspense fallback={<p>Loading…</p>}><RegistrationControls/></Suspense>}/>
            <Route path="registration-delivery" element={<Suspense fallback={<p>Loading…</p>}><RegistrationControls deliveriesOnly/></Suspense>}/>
            <Route path="dashboard" element={<Dashboard />} />
            <Route path="expos" element={<Expos />} />
            <Route path="expos/:expoId" element={<ExpoDetail />} />
            <Route path="clients" element={<Clients />} />
            <Route path="clients/:id" element={<ClientDetails />} />
            <Route path="booths" element={<Booths />} />
            <Route path="booths/:boothId" element={<BoothDetail />} />
            <Route path="deals" element={<DealsPage />} />
            <Route path="deals/:id" element={<DealDetailPage />} />
            <Route path="finance" element={<FinancePage />} />
            <Route path="accounting" element={<Suspense fallback={<p role="status">Loading accounting…</p>}><AccountingPage/></Suspense>} />
            <Route path="invoices" element={<Suspense fallback={<p role="status">Loading invoices…</p>}><Invoices/></Suspense>} />
            <Route path="invoices/:id" element={<Suspense fallback={<p role="status">Loading invoice…</p>}><Invoices/></Suspense>} />
            <Route path="commissions" element={<CommissionsPage />} />
            <Route path="tasks" element={<TasksPage />} />
            <Route path="tickets" element={<TasksPage key="tickets" initialTab="tickets" />} />
            <Route path="users" element={<UsersPage />} />
            <Route path="sponsorship" element={<Sponsorship />} />
            <Route path="exhibitors" element={<Exhibitors />} />
            <Route path="payments" element={<Payments />} />
            <Route path="proposals" element={<ProposalSystem />} />
            <Route path="meetings" element={<Meetings />} />
            <Route path="hr" element={<HR />} />
            <Route path="contracts" element={<Documents />} />
            <Route path="chat" element={<ChatPage />} />
            <Route path="analytics" element={<AnalyticsPage />} />
            <Route path="advanced" element={<AdvancedPage />} />
            <Route path="notifications" element={<NotificationsPage />} />
            <Route path="settings" element={<SettingsPage />} />
            <Route path="user-testing" element={<DiagnosticsPage />} />
            <Route path="performance" element={<DiagnosticsPage performance />} />
            <Route path="design" element={<DesignPage />} />
            <Route path="modern-delete" element={<DeleteShowcasePage />} />
            <Route path="profile" element={<ProfilePage />} />
            <Route path="search" element={<SearchPage />} />
            <Route path="workspace" element={<WorkflowWorkspace/>}/><Route path="help" element={<HelpPage />} />
          </Route>
          {/* ADD ALL CUSTOM ROUTES ABOVE THE CATCH-ALL "*" ROUTE */}
          <Route path="*" element={<NotFound />} />
        </Routes>
      </HashRouter>
    </TooltipProvider>
        </CurrencyProvider>
      </AuthProvider>
    </SystemSettingsProvider>
  </QueryClientProvider>
);

export default App;
