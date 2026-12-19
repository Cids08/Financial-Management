import { Suspense, lazy } from 'react'
import { PageSkeleton } from './components/LoadingSkeleton'
import { Routes, Route, Navigate } from 'react-router-dom'
import ProtectedRoute from './components/ProtectedRoute'
import RequirePermission from './components/RequirePermission'
import AuthExpiredListener from './components/AuthExpiredListener'
import ForcedLogoutListener from './components/ForcedLogoutListener'
import MustChangePasswordListener from './components/MustChangePasswordListener'
import SingleTabSessionGuard from './components/SingleTabSessionGuard'
import { CompanyProvider } from './context/CompanyContext'
import { usePermissions } from './context/PermissionsContext'
import DashboardLayout from './layouts/DashboardLayout'
const DashboardRouter = lazy(() => import('./pages/DashboardRouter'))
const PlaceholderPage = lazy(() => import('./pages/PlaceholderPage'))
const Profile = lazy(() => import('./pages/Profile'))
const Notifications = lazy(() => import('./pages/Notifications'))
const Users = lazy(() => import('./pages/Users'))
const Roles = lazy(() => import('./pages/Roles'))
const Customers = lazy(() => import('./pages/Customers'))
const Suppliers = lazy(() => import('./pages/Suppliers'))
const Collectors = lazy(() => import('./pages/Collectors'))
const Departments = lazy(() => import('./pages/Departments'))
const CashAccounts = lazy(() => import('./pages/CashAccounts'))
const FixedAssets = lazy(() => import('./pages/FixedAssets'))
const ExpenseCategories = lazy(() => import('./pages/ExpenseCategories'))
const ChartOfAccounts = lazy(() => import('./pages/ChartOfAccounts'))
const Titles = lazy(() => import('./pages/Titles'))
const AccountsReceivable = lazy(() => import('./pages/AccountsReceivable'))
const Collections = lazy(() => import('./pages/Collections'))
const AccountsPayable = lazy(() => import('./pages/AccountsPayable'))
const Disbursements = lazy(() => import('./pages/Disbursements'))
const Budgets = lazy(() => import('./pages/Budgets'))
const BudgetRequests = lazy(() => import('./pages/BudgetRequests'))
const Expenses = lazy(() => import('./pages/Expenses'))
const TaxObligations = lazy(() => import('./pages/Taxobligations'))
const Generalledger = lazy(() => import('./pages/Generalledger'))
const FinancialForecasting = lazy(() => import('./pages/FinancialForecasting'))
const AIRecommendations = lazy(() => import('./pages/AIRecommendations'))
const Reports = lazy(() => import('./pages/Reports'))
const AuditLogs = lazy(() => import('./pages/AuditLogs'))
const Settings = lazy(() => import('./pages/Settings'))
const Logout = lazy(() => import('./pages/Logout'))
const Login = lazy(() => import('./pages/Login'))

/** Settings only has settings.manage forms  -  staff/collector get bounced to
 *  My Profile instead of a page that would render as an empty shell. */
function SettingsGate({ children }) {
  const { hasPermission, loading } = usePermissions()
  if (loading) return <PageSkeleton />
  return hasPermission('settings.manage') ? children : <Navigate to="/profile" replace />
}

export default function App() {
  return (
    <>
      <AuthExpiredListener />
      <SingleTabSessionGuard />
      <MustChangePasswordListener />
      <Suspense fallback={<PageSkeleton />}>
      <Routes>
      {/* Standalone  -  no sidebar/header/footer chrome */}
      {/* Login is the landing page */}
      <Route path="/" element={<Login />} />
      <Route path="/login" element={<Login />} />
      <Route path="/logout" element={<Logout />} />

      {/* Everything below requires an authenticated session.
          CompanyProvider is scoped here  -  inside ProtectedRoute  -  rather
          than around the whole app, because it fetches GET /api/settings
          on mount, which requires auth:sanctum. Wrapping the whole router
          meant that fetch fired on the public /login screen too, before
          any token existed, producing a 401 on page load every time. */}
      <Route element={<ProtectedRoute />}>
        <Route element={
          <CompanyProvider>
            {/* ForcedLogoutListener needs a valid token to subscribe to
                this user's private channel, so it's mounted here rather
                than alongside AuthExpiredListener above  -  that one has to
                run even on the public /login screen, this one can't. */}
            <ForcedLogoutListener />
            <DashboardLayout />
          </CompanyProvider>
        }>
          {/* Open to every authenticated user  -  DashboardRouter picks the
              right component per role (Collector/Staff get their own
              simplified view, Admin/Super Admin get the full dashboard).
              No permission gate here, matching that the module isn't
              "Admin-only", it's "role-aware". */}
          <Route path="/dashboard" element={<DashboardRouter />} />

          {/* User Management */}
          <Route path="/user-management/users" element={
            <RequirePermission permission="users.view">
              <Users crumbs={['User Management', 'Users']} />
            </RequirePermission>
          } />
          <Route path="/user-management/roles" element={
            <RequirePermission permission="roles.view">
              <Roles crumbs={['User Management', 'Roles']} />
            </RequirePermission>
          } />

          {/* Master Data */}
          <Route path="/master-data/customers" element={
            <RequirePermission permission="customers.view">
              <Customers crumbs={['Master Data', 'Customers']} />
            </RequirePermission>
          } />
          <Route path="/master-data/suppliers" element={
            <RequirePermission permission="suppliers.view">
              <Suppliers crumbs={['Master Data', 'Suppliers']} />
            </RequirePermission>
          } />
          <Route path="/master-data/collectors" element={
            <RequirePermission permission="collectors.view">
              <Collectors crumbs={['Master Data', 'Collectors']} />
            </RequirePermission>
          } />
          <Route path="/master-data/departments" element={
            <RequirePermission permission="departments.manage">
              <Departments crumbs={['Master Data', 'Departments']} />
            </RequirePermission>
          } />
          <Route path="/master-data/cash-accounts" element={
            <RequirePermission permission="cash-accounts.manage">
              <CashAccounts crumbs={['Master Data', 'Cash Accounts']} />
            </RequirePermission>
          } />
          <Route path="/master-data/fixed-assets" element={
            <RequirePermission permission="fixed-assets.view">
              <FixedAssets crumbs={['Master Data', 'Fixed Assets']} />
            </RequirePermission>
          } />
          {/* New  -  matches menuData.js's new sidebar entry and the
              expense-categories.view/.manage permissions already
              enforced by routes/api.php + ExpenseCategoryPolicy. */}
          <Route path="/master-data/expense-categories" element={
            <RequirePermission permission="expense-categories.manage">
              <ExpenseCategories crumbs={['Master Data', 'Expense Categories']} />
            </RequirePermission>
          } />
          <Route path="/master-data/chart-of-accounts" element={
            <RequirePermission permission="chart-of-accounts.manage">
              <ChartOfAccounts crumbs={['Master Data', 'Chart of Accounts']} />
            </RequirePermission>
          } />
          <Route path="/master-data/titles" element={
            <RequirePermission permission="users.view">
              <Titles crumbs={['Master Data', 'Titles']} />
            </RequirePermission>
          } />

          {/* Financial Transactions */}
          <Route path="/transactions/receivable" element={
            // ar.view stays on the Collector role for the API scope only.
            // ar.manage gates every UI entry point (sidebar, search, direct URL)
            // so collectors cannot reach the AR page by any path.
            <RequirePermission permission="ar.manage">
              <AccountsReceivable crumbs={['Financial Transactions', 'Accounts Receivable']} />
            </RequirePermission>
          } />
          <Route path="/transactions/collections" element={
            <RequirePermission permission="collections.view">
              <Collections crumbs={['Financial Transactions', 'Collections']} />
            </RequirePermission>
          } />
          <Route path="/transactions/payable" element={
            <RequirePermission permission="ap.view">
              <AccountsPayable crumbs={['Financial Transactions', 'Accounts Payable']} />
            </RequirePermission>
          } />
          <Route path="/transactions/disbursements" element={
            <RequirePermission permission="disbursements.view">
              <Disbursements crumbs={['Financial Transactions', 'Disbursements']} />
            </RequirePermission>
          } />
          {/* Budgets is a normal gated module  -  menuxified in menuData.js
              (budgets.view sidebar entry), its budgets.view/.manage/.approve
              permissions are seeded by RolesAndPermissionsSeeder, and
              routes/api.php enforces them server-side. It MUST be gated here
              like its siblings, otherwise a user without budgets.view can
              reach the page shell and hit 403'd API calls. */}
          <Route path="/transactions/budget-requests" element={
            <RequirePermission permission="budgets.view">
              <BudgetRequests crumbs={['Financial Transactions', 'Budget Plans']} />
            </RequirePermission>
          } />
          <Route path="/transactions/budgets" element={
            <RequirePermission permission="budgets.view">
              <Budgets crumbs={['Financial Transactions', 'Budget Monitoring']} />
            </RequirePermission>
          } />
          <Route path="/transactions/expenses" element={
            <RequirePermission permission="expenses.view">
              <Expenses crumbs={['Financial Transactions', 'Expenses']} />
            </RequirePermission>
          } />
          <Route path="/transactions/tax-obligations" element={
            <RequirePermission permission="tax.view">
              <TaxObligations crumbs={['Financial Transactions', 'Tax Obligations']} />
            </RequirePermission>
          } />

          {/* Accounting */}
          <Route path="/accounting/general-ledger" element={
            <RequirePermission permission="general-ledger.view">
              <Generalledger crumbs={['Accounting', 'General Ledger']} />
            </RequirePermission>
          } />

          {/* Analytics */}
          <Route path="/analytics/forecasting" element={
            <RequirePermission permission="forecasting.view">
              <FinancialForecasting crumbs={['Analytics', 'Financial Forecasting']} />
            </RequirePermission>
          } />
          <Route path="/analytics/ai-recommendations" element={
            <RequirePermission permission="ai.view">
              <AIRecommendations crumbs={['Analytics', 'AI Financial Recommendations']} />
            </RequirePermission>
          } />

          {/* Standalone */}
          <Route path="/reports" element={
            <RequirePermission permission="reports.view">
              <Reports crumbs={['Reports']} />
            </RequirePermission>
          } />
          {/* New  -  system-wide audit trail across every module (Tax
              Obligations, Expenses, etc.), not tied to any one module's
              own permission. Matches the hyphenated slug convention
              (cash-accounts.view, general-ledger.view) rather than the
              short forms used for tax/ai  -  "audit-logs" is two words. */}
          <Route path="/system/audit-logs" element={
            <RequirePermission permission="audit-logs.view">
              <AuditLogs crumbs={['System', 'Audit Logs']} />
            </RequirePermission>
          } />
          {/* Settings, Profile, and Notifications are intentionally NOT
              wrapped in RequirePermission  -  all three are "my own
              account" pages, open to every authenticated user regardless
              of role. Notifications matches this same pattern: its
              routes/api.php group (GET /notifications, .../unread-count,
              PATCH .../read-all, PATCH .../{id}/read, DELETE .../{id}) has
              no `permission:` middleware on any of those routes  -  only
              auth:sanctum, same as Profile  -  so it stays ungated here too.
              The Company Branding EDIT form inside Settings.jsx checks
              settings.manage itself, which is the correct place for that
              narrower restriction. */}
          <Route path="/settings" element={<SettingsGate><Settings crumbs={['Settings']} /></SettingsGate>} />
          <Route path="/profile" element={<Profile />} />
          <Route path="/notifications" element={<Notifications crumbs={['Notifications']} />} />
        </Route>
      </Route>

      {/* Fallback: unknown routes go to login */}
      <Route path="*" element={<Navigate to="/" replace />} />
      </Routes>
      </Suspense>
    </>
  )
}