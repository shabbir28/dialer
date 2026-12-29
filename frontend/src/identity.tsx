import { useEffect, useState } from 'react'
import './user-form.css'
import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { keepPreviousData, useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Navigate, useLocation, useNavigate } from 'react-router-dom'
import { UserRound, Eye, EyeOff, KeyRound, LogOut, Plus, ShieldCheck } from 'lucide-react'
import { ApiError, apiRequest, initializeCsrf } from './workspace-api'
import { useAppMode } from './app-mode'
import { useWorkspace } from './workspace-context'
import { customRoleLabel, isCustomRole, platformRoleLabel, platformRoles, platformRoleLabels, type SessionUser } from './workspace-types'
import { DataTable } from './DataTable'
import { extensionProfilesUrl, NewUserExtension, UserExtension } from './modules/management/UserExtension'
import { UserOrganizationAccess } from './modules/management/UserOrganizationAccess'
import { assignCampaigns, CampaignAccessEditor, CampaignsCell, NewUserCampaignPicker, useCampaignAssignments } from './modules/management/CampaignAccess'
import { TwoFactorPanel } from './modules/security/TwoFactorPanel'
import { SessionsPanel } from './modules/security/SessionsPanel'
import { LoginHistoryRows } from './modules/security/LoginHistory'
import { UserDetail } from './modules/security/UserDetail'
import { useDisplaySettings } from './modules/system/display-settings'
import { filterQuery, noFilters, UserFilterBar, type UserFilters } from './modules/security/UserFilters'
import { usePlatformRoles } from './modules/management/platform-roles'
import './modules/management/outbound.css'
import { downloadInventory } from './modules/inventory-csv'
import { readDirectory } from './modules/organizations/directory'
import {
  Button,
  DirtyFormGuard,
  EmptyState,
  ErrorState,
  Field,
  Modal,
  PageHeader,
  RegisterSummary,
  Skeleton,
  Status,
  Tabs,
} from './ui'

const credentials = z.object({
  email: z.email('Enter a valid email address.'),
  password: z.string().min(1, 'Enter your password.'),
  code: z.string().max(32).optional(),
})
const newUser = z.object({
  name: z.string().trim().min(1, 'Enter a name.').max(100),
  email: z.email('Enter a valid email address.').max(254).endsWith('@goconnectivo.com', 'Use an @goconnectivo.com email address.'),
  password: z
    .string()
    .min(8, 'Use at least 8 characters.')
    .refine(
      (v) => new TextEncoder().encode(v).length <= 72 && !v.includes('\u0000'),
      'Use at most 72 bytes without null characters.',
    ),
  role: z.string().regex(/^(?:admin|super_admin|agent|team_lead|custom:[1-9][0-9]{0,17})?$/, 'Select an available platform role.'),
  organization_id: z.number().int().positive().optional(),
  extension_id: z.number().int().positive().optional(),
  team_id: z.number().int().positive().optional(),
  level: z.number().int().min(1).max(8).optional(),
})

function needsWorkspace(role: string) {
  return role === 'agent' || role === 'team_lead' || isCustomRole(role)
}
export type PlatformUser = Omit<SessionUser, 'permissions'> & { active: boolean; two_factor?: boolean; receives_queue_calls?: boolean; inbound_answer?: 'direct' | 'ring'; dids?: { id: number; name: string; number: string; via: 'group' | 'extension' }[]; last_login_at?: string | null; memberships?: { organization_id: number; organization: string; team_id: number | null; team: string | null }[] }
const levelNames = ['Agent', 'Team Lead', 'Team Lead', 'QA', 'Campaign Admin', 'Operations Admin', 'Admin', 'Super Admin']
const statusOf = (user: PlatformUser) => user.status ?? (user.active ? 'active' : 'inactive')
type Audit = {
  id: number
  actor_id: number | null
  action: string
  scope: string
  resource_id: string | number | null
  request_id: string
  created_at: string
}
function errorText(error: unknown) {
  return error instanceof ApiError
    ? error.message + (error.requestId ? ' Reference ' + error.requestId : '')
    : 'The local API could not be reached.'
}
function useRecords<T>(name: string, url: string) {
  const { session } = useWorkspace()
  return useInfiniteQuery({
    queryKey: ['identity', name, session?.id],
    initialPageParam: 1,
    queryFn: ({ pageParam, signal }) =>
      apiRequest<T[]>(url + '?page=' + pageParam + '&per_page=100', { signal }),
    getNextPageParam: (last, pages) => {
      const loaded = pages.reduce((sum, p) => sum + p.data.length, 0)
      return last.data.length && typeof last.meta.total === 'number' && loaded < last.meta.total
        ? pages.length + 1
        : undefined
    },
  })
}
function SaveError({ error }: { error: unknown }) {
  return error ? <ErrorState message={errorText(error)} /> : null
}
/** The note left behind when an administrator logged this browser out from the live monitor (kept for ten minutes). */
function readSignedOut(): { message: string } | null {
  try {
    const saved = JSON.parse(sessionStorage.getItem('dialvora.signed-out') ?? 'null')
    if (saved && typeof saved.message === 'string' && Date.now() - Number(saved.at) < 600_000) return { message: saved.message }
  } catch { /* nothing saved */ }
  return null
}
function SignedOutNotice({ message, onClose }: { message: string; onClose: () => void }) {
  return (
    <div className="signed-out-card" role="alert">
      <span className="signed-out-icon" aria-hidden="true"><LogOut size={20} /></span>
      <div className="signed-out-text">
        <strong>You have been logged out</strong>
        <p>{message}</p>
        <small>Your current call was ended and your status was cleared. Sign in again to continue, or ask your supervisor if this was a surprise.</small>
      </div>
      <button type="button" className="signed-out-close" aria-label="Dismiss this message" onClick={onClose}>×</button>
    </div>
  )
}
export function LoginPage() {
  const [signedOut, setSignedOut] = useState(readSignedOut)
  const dismissNotice = () => { try { sessionStorage.removeItem('dialvora.signed-out') } catch { /* ignore */ } setSignedOut(null) }
  const { session, signedIn, sessionLoading } = useWorkspace()
  const navigate = useNavigate(),
    location = useLocation()
  const [visible, setVisible] = useState(false)
  const intended = location.state?.next
  const intendedPath = typeof intended === 'string' ? intended.split('?')[0] ?? '' : ''
  const destination =
    /^\/(?!\/)[a-z\d/-]*$/i.test(intendedPath) && !['/sign-in', '/agent', '/supervisor'].includes(intendedPath)
      ? intended
      : '/'
  const {
    register,
    handleSubmit,
    resetField,
    formState: { errors },
  } = useForm<z.infer<typeof credentials>>({ resolver: zodResolver(credentials) })
  const login = useMutation({
    mutationFn: async (values: z.infer<typeof credentials>) => {
      await initializeCsrf()
      return (
        await apiRequest<SessionUser>('/api/v1/auth/login', { method: 'POST', body: JSON.stringify({ ...values, code: values.code?.trim() || undefined }) })
      ).data
    },
    onSuccess: (user) => {
      try { sessionStorage.removeItem('dialvora.signed-out') } catch { /* ignore */ }
      signedIn(user)
      navigate(destination, { replace: true })
    },
    onSettled: () => resetField('password'),
  })
  const needsCode = login.error instanceof ApiError && login.error.fields.code !== undefined
  if (session) return <Navigate to={destination} replace />
  return (
    <>
      <div className="signin-heading">
        <h1>Sign in</h1>
        <p>Access your Dialvora contact center workspace.</p>
      </div>
      {signedOut && <SignedOutNotice message={signedOut.message} onClose={dismissNotice} />}
      <form className="signin-form" noValidate onSubmit={handleSubmit((values) => login.mutate(values))}>
        <div className="field">
          <label htmlFor="signin-email">Email address</label>
          <input
            {...register('email')}
            id="signin-email"
            type="email"
            placeholder="you@company.com"
            autoComplete="username"
            aria-invalid={!!errors.email}
            aria-describedby={errors.email ? 'signin-email-error' : undefined}
            required
          />
          {errors.email && <small id="signin-email-error" role="alert">{errors.email.message}</small>}
        </div>
        <div className="field">
          <label htmlFor="signin-password">Password</label>
          <div className="signin-password">
            <input
              {...register('password')}
              id="signin-password"
              type={visible ? 'text' : 'password'}
              placeholder="Enter your password"
              autoComplete="current-password"
              aria-invalid={!!errors.password}
              aria-describedby={errors.password ? 'signin-password-error' : undefined}
              required
            />
            <button
              type="button"
              aria-label={visible ? 'Hide password' : 'Show password'}
              aria-pressed={visible}
              onClick={() => setVisible(!visible)}
            >
              {visible ? <EyeOff aria-hidden="true" size={17} /> : <Eye aria-hidden="true" size={17} />}
            </button>
          </div>
          {errors.password && <small id="signin-password-error" role="alert">{errors.password.message}</small>}
        </div>
        {needsCode && (
          <div className="field">
            <label htmlFor="signin-code">Authenticator or recovery code</label>
            <input {...register('code')} id="signin-code" inputMode="text" autoComplete="one-time-code" maxLength={32} autoFocus />
            <small role="status">
              {login.error instanceof ApiError && login.error.fields.code === 'two_factor_required'
                ? 'This account uses two-factor authentication. Enter the code from your authenticator app.'
                : login.error?.message}
            </small>
          </div>
        )}
        {!needsCode && <SaveError error={login.error} />}
        <Button type="submit" variant="primary" disabled={login.isPending || sessionLoading}>
          {login.isPending ? 'Signing in…' : 'Sign in'}
        </Button>
      </form>
    </>
  )
}
function LoginHistoryModal({ user, onClose }: { user: PlatformUser; onClose: () => void }) {
  return <Modal title={'Sign-in history: ' + user.name} onClose={onClose}>
    <LoginHistoryRows path={'/api/v1/identity/users/' + user.id + '/login-history'} />
    <div className="actions"><Button onClick={onClose}>Close</Button></div>
  </Modal>
}
export function AccessPage() {
  const { session } = useWorkspace()
  if (!session) return null
  return (
    <>
      <PageHeader
        title="My access"
        description="Your authenticated profile and active platform permissions."
      />
      <div className="page-stack">
        <section className="panel">
          <div className="panel-heading">
            <h2>Account</h2>
            <UserRound />
          </div>
          <dl className="access-strip">
            <div>
              <dt>Name</dt>
              <dd>{session.name}</dd>
            </div>
            <div>
              <dt>Email</dt>
              <dd>{session.email}</dd>
            </div>
            <div>
              <dt>Platform role</dt>
              <dd>
                <Status>{platformRoleLabel(session)}</Status>
              </dd>
            </div>
          </dl>
        </section>
        <section className="panel">
          <div className="panel-heading">
            <h2>Effective permissions</h2>
            <ShieldCheck />
          </div>
          {session.permissions.length ? (
            <ul className="permission-list">
              {session.permissions.map((p) => (
                <li key={p}>
                  <KeyRound />
                  <code>{p}</code>
                </li>
              ))}
            </ul>
          ) : (
            <EmptyState title="No platform permissions">
              Organization membership determines access to tenant resources.
            </EmptyState>
          )}
        </section>
        <TwoFactorPanel />
        <SessionsPanel />
        <section className="panel">
          <div className="panel-heading"><h2>My sign-in history</h2></div>
          <LoginHistoryRows path="/api/v1/auth/login-history" />
        </section>
      </div>
    </>
  )
}
export function UserEditor({
  user,
  onClose,
  onSaved,
}: {
  user: PlatformUser | null
  onClose: () => void
  onSaved: () => void
}) {
  const { session, orgId, organizations, notify } = useWorkspace()
  const cache = useQueryClient()
  // Campaigns chosen in "Add user"; saved right after the account is created.
  const [newCampaigns, setNewCampaigns] = useState<Set<number>>(() => new Set())
  const canAssignBuiltIns = session?.permissions.includes('identity.users.manage') === true
  // A Team Lead edits the name only; roles, workspaces and extensions stay with the administrators.
  const leadOnly = session?.role === 'team_lead'
  const roles = usePlatformRoles()
  const workspaces = organizations.filter(organization => organization.role === 'owner' || organization.role === 'manager')
  const [confirmDiscard, setConfirmDiscard] = useState(false)
  const [tab,setTab]=useState('Profile')
  const schema = user
    ? newUser.extend({ email: z.string(), password: z.string() })
    : newUser.refine((values) => values.role !== '', { path: ['role'], message: 'Select a role.' })
      .refine((values) => (!needsWorkspace(values.role) && values.extension_id === undefined) || values.organization_id !== undefined,
        { path: ['organization_id'], message: 'Choose a workspace.' })
  const {
    control,
    register,
    handleSubmit,
    formState: { errors, isDirty },
    setError,
    setValue,
    clearErrors,
  } = useForm<z.infer<typeof newUser>>({
    resolver: zodResolver(schema),
    defaultValues: {
      name: user?.name ?? '',
      role: user?.restricted_access ? '' : (user?.role ?? (canAssignBuiltIns ? 'admin' : '')),
      organization_id: workspaces.find(workspace => workspace.id === orgId)?.id,
      email: user?.email ?? '',
      password: '',
    },
  })
  const selectedRole = useWatch({ control, name: 'role' })
  const workspaceId = useWatch({ control, name: 'organization_id' })
  useEffect(() => {
    // The Access tab has no workspace field; fall back to the first workspace this person can manage.
    if (!user && workspaceId === undefined && workspaces[0]) setValue('organization_id', workspaces[0].id)
  }, [user, workspaceId, workspaces, setValue])
  const extensionId = useWatch({ control, name: 'extension_id' })
  const teamId = useWatch({ control, name: 'team_id' })
  const levelValue = useWatch({ control, name: 'level' })
  const assigningWorkspace = !user && needsWorkspace(selectedRole)
  const choosingGroup = !user && selectedRole === 'agent' && tab === 'Access' && !!workspaceId
  const teamsUrl = `/api/v1/organizations/${workspaceId}/teams`
  const teams = useQuery({
    queryKey: ['directory', teamsUrl], enabled: choosingGroup,
    queryFn: ({ signal }) => readDirectory<{ id: number; name: string }>(teamsUrl, signal),
  })
  const workspacePicker = (
    <Field label="Workspace" error={errors.organization_id?.message}>
      <select value={workspaceId ?? ''} aria-invalid={!!errors.organization_id} onChange={event => {
        setValue('organization_id', event.target.value ? Number(event.target.value) : undefined, { shouldDirty: true })
        setValue('extension_id', undefined, { shouldDirty: true })
        setValue('team_id', undefined, { shouldDirty: true })
        setNewCampaigns(new Set())
        clearErrors(['organization_id', 'extension_id', 'team_id'])
      }}>
        <option value="">Choose a workspace</option>
        {workspaces.map(workspace => <option key={workspace.id} value={workspace.id}>{workspace.name}</option>)}
      </select>
    </Field>
  )
  const save = useMutation({
    mutationFn: async ({ organization_id, team_id, ...values }: z.infer<typeof newUser>) => {
      await initializeCsrf()
      return apiRequest(user ? '/api/v1/identity/users/' + user.id : '/api/v1/identity/users', {
        method: user ? 'PATCH' : 'POST',
        body: JSON.stringify(user
          ? { name: values.name, ...(values.role && !leadOnly ? { role: values.role } : {}), ...(values.level && values.level !== user.level ? { level: values.level } : {}) }
          : {
              ...values,
              ...(needsWorkspace(values.role) || values.extension_id ? { organization_id } : {}),
              ...(values.role === 'agent' && team_id ? { team_id } : {}),
            }),
      })
    },
    onSuccess: async (created, { organization_id, extension_id }) => {
      if (!user && organization_id && newCampaigns.size) {
        const id = (created as { data?: { id?: number } }).data?.id
        try {
          if (id) await assignCampaigns(organization_id, id, [...newCampaigns])
          void cache.invalidateQueries({ queryKey: ['campaign-assignments'] })
        } catch {
          notify("User created, but campaign access was not saved. Open the user's Access tab to assign campaigns.")
        }
      }
      if (!user && extension_id && organization_id) {
        void cache.invalidateQueries({ queryKey: ['register', extensionProfilesUrl(organization_id)] })
        void cache.invalidateQueries({ queryKey: ['softphone', organization_id] })
      }
      onSaved()
    },
    onError: (error) => {
      if (error instanceof ApiError) {
        for (const key of ['name', 'role', 'email', 'password', 'organization_id', 'extension_id', 'team_id'] as const) {
          if (error.fields[key]) setError(key, { message: error.fields[key] })
        }
        if (error.fields.extension_id) {
          setTab('Extension')
          void cache.invalidateQueries({ queryKey: ['register', extensionProfilesUrl(workspaceId)] })
          void cache.invalidateQueries({ queryKey: ['registry', `/api/v1/organizations/${workspaceId}/carrier-assets`] })
        }
        else if (error.fields.organization_id) setTab(assigningWorkspace ? 'Access' : 'Extension')
        else if (error.fields.role || error.fields.team_id) setTab('Access')
        else if (error.fields.name || error.fields.email || error.fields.password) setTab('Profile')
      }
    },
  })
  function close() {
    if (save.isPending) return
    if (isDirty) {
      setConfirmDiscard(true)
      return
    }
    onClose()
  }
  return (
    <Modal editor title={confirmDiscard ? 'Discard changes?' : user ? 'Edit user' : 'Add user'} onClose={close}>
      {confirmDiscard ? (
        <>
          <p>The unsaved changes will be lost.</p>
          <div className="actions">
            <Button onClick={() => setConfirmDiscard(false)}>Keep editing</Button>
            <Button variant="danger" onClick={onClose}>
              Discard
            </Button>
          </div>
        </>
      ) : (
        <form className="form-stack user-form" noValidate onSubmit={handleSubmit((v) => save.mutate(v), (invalid) => {
          if (invalid.extension_id) setTab('Extension')
          else if (invalid.organization_id) setTab(assigningWorkspace ? 'Access' : 'Extension')
          else setTab(invalid.role || invalid.team_id ? 'Access' : 'Profile')
        })}>
          <Tabs label="User sections" tabs={(leadOnly ? ['Profile'] : ['Profile', 'Access', 'Extension']).map(id => ({ id, label: id }))} value={tab} onChange={setTab} />
          <section hidden={tab !== 'Profile'} className="space-y-3 user-grid">
            <Field label="Name" error={errors.name?.message}>
              <input {...register('name')} required maxLength={100} />
            </Field>
            {user ? (
              <Field label="Sign-in email"><input value={user.email} type="email" readOnly /></Field>
            ) : (
              <>
                <Field label="Email" error={errors.email?.message}>
                  <input {...register('email')} type="email" required autoComplete="off" />
                </Field>
                <Field label="Password" error={errors.password?.message}>
                  <input
                    {...register('password')}
                    type="password"
                    autoComplete="new-password"
                    required
                    minLength={8}
                  />
                </Field>
              </>
            )}
          </section>
          <section hidden={tab !== 'Access'} className="space-y-3 user-grid">
            <Field label="Platform role" error={errors.role?.message}>
              <select {...register('role')} aria-invalid={!!errors.role}>
                {user?.restricted_access && <option value="">Keep existing restricted access</option>}
                {!canAssignBuiltIns && <><option value="">Select a role</option><option value="agent">Agent</option></>}
                {canAssignBuiltIns && platformRoles.map(role => <option key={role} value={role}>{platformRoleLabels[role]}</option>)}
                {user && isCustomRole(user.role) && !roles.data?.some(role => role.role === user.role) &&
                  <option value={user.role}>{platformRoleLabel(user)}</option>}
                {roles.data?.map(role => <option key={role.role} value={role.role}>{customRoleLabel(role.name)}</option>)}
              </select>
            </Field>
            {canAssignBuiltIns && (
              <Field label="User level (1 to 8)">
                <select value={levelValue ?? user?.level ?? ''} onChange={event => setValue('level', event.target.value ? Number(event.target.value) : undefined, { shouldDirty: true })}>
                  <option value="">{user ? 'Keep current' : 'Default for the role'}</option>
                  {levelNames.map((name, index) => <option key={name} value={index + 1}>{index + 1} · {name}</option>)}
                </select>
                <small>The level is a label and an authority ceiling. What the user can do still comes from the role and permissions.</small>
              </Field>
            )}
            {roles.isPending && <p role="status">Loading custom roles…</p>}
            {roles.isError && <ErrorState message="Could not load custom roles." retry={() => void roles.refetch()} />}
            {choosingGroup && (teams.isError ? <ErrorState message="Could not load user groups." retry={() => void teams.refetch()} /> : (
              <Field label="User group" error={errors.team_id?.message}>
                <select value={teamId ?? ''} disabled={teams.isPending} onChange={event => {
                  setValue('team_id', event.target.value ? Number(event.target.value) : undefined, { shouldDirty: true })
                  clearErrors('team_id')
                }}>
                  <option value="">{teams.isPending ? 'Loading groups…' : 'No group'}</option>
                  {teams.data?.map(team => <option key={team.id} value={team.id}>{team.name}</option>)}
                </select>
              </Field>
            ))}
            {!user && !!workspaceId && (
              <NewUserCampaignPicker organization={workspaceId} role={selectedRole} value={newCampaigns} onChange={setNewCampaigns} disabled={save.isPending} />
            )}
            {user?.active && tab === 'Access' && <UserOrganizationAccess userId={user.id} />}
            {user?.active && tab === 'Access' && <CampaignAccessEditor user={user} />}
          </section>
          {tab === 'Extension' && (user ? (
            user.active ? <UserExtension userId={user.id} /> : <p>Extension assignment requires an active account.</p>
          ) : (
            <section className="space-y-3">
              {workspacePicker}
              <NewUserExtension workspaceId={workspaceId} value={extensionId} error={errors.extension_id?.message} onChange={id => {
                setValue('extension_id', id, { shouldDirty: true })
                clearErrors('extension_id')
              }} />
            </section>
          ))}
          <SaveError error={save.error} />
          <DirtyFormGuard dirty={isDirty && !save.isSuccess} />
          <div className="actions">
            <Button type="submit" variant="primary" disabled={save.isPending}>
              {save.isPending ? 'Saving…' : 'Save user'}
            </Button>
            <Button onClick={close}>Cancel</Button>
          </div>
        </form>
      )}
    </Modal>
  )
}
export function UsersPage() {
  const { session, notify } = useWorkspace(),
    cache = useQueryClient()
  // A Team Lead manages the agents shown to them (the server checks each one); everyone else needs full user management.
  const canManage = !!session?.permissions.includes('identity.users.manage') || !!session?.permissions.includes('identity.users.manage_team') || !!session?.permissions.includes('identity.users.manage_campaign'),
    canCreate = !!session?.permissions.includes('identity.users.manage') || !!session?.permissions.includes('identity.users.create_custom') || !!session?.permissions.includes('identity.users.manage_campaign'),
    canRevoke = !!session?.permissions.includes('identity.sessions.revoke') || !!session?.permissions.includes('identity.users.manage_team')
  const [filters, setFilters] = useState<UserFilters>(noFilters)
  const [page, setPage] = useState(1)
  const pageSetting = useDisplaySettings().admin_records_per_page
  const [chosenSize, setSize] = useState<number | null>(null)
  const size = chosenSize ?? (pageSetting > 0 ? pageSetting : 25)
  const [detail, setDetail] = useState<number | null>(null)
  const filterString = filterQuery(filters).toString()
  const query = useQuery({
    queryKey: ['identity', 'users', filterString, page, size],
    placeholderData: keepPreviousData,
    queryFn: ({ signal }) => apiRequest<PlatformUser[]>('/api/v1/identity/users?' + (filterString ? filterString + '&' : '') + 'page=' + page + '&per_page=' + size, { signal }),
  })
  const campaignAssignments = useCampaignAssignments()
  const exportUsers=useMutation({mutationFn:async()=>{
    const all=await readDirectory<PlatformUser>('/api/v1/identity/users' + (filterString ? '?' + filterString : ''),new AbortController().signal)
    downloadInventory('users.csv',[['ID','Name','Email','Platform role','Level','Status','Two-factor','Last sign-in','Workspaces'],...all.map(u=>[u.id,u.name,u.email,platformRoleLabel(u),u.level ?? '',statusOf(u),u.two_factor ? 'on' : 'off',u.last_login_at ?? '',(u.memberships ?? []).map(m=>m.organization).join('; ')])])
  },onError:()=>notify('Could not export the user directory.')})
  const rows = query.data?.data ?? []
  const changeFilters = (next: UserFilters) => { setFilters(next); setPage(1) }
  const [editor, setEditor] = useState<PlatformUser | 'create' | null>(null)
  const [action, setAction] = useState<{ user: PlatformUser; type: 'revoke' | 'deactivate' | 'delete' | 'suspend' | 'resume' } | null>(null)
  const [history, setHistory] = useState<PlatformUser | null>(null)
  const mode = useAppMode()
  const perform = useMutation({
    mutationFn: async () => {
      if (!action) return
      await initializeCsrf()
      const p = '/api/v1/identity/users/' + action.user.id
      const post = action.type === 'revoke' || action.type === 'suspend' || action.type === 'resume'
      return apiRequest(action.type === 'revoke' ? p + '/revoke-sessions' : action.type === 'suspend' ? p + '/suspend' : action.type === 'resume' ? p + '/resume' : action.type === 'delete' ? p + '/account' : p, {
        method: post ? 'POST' : 'DELETE',
        body: post ? '{}' : undefined,
      })
    },
    onSuccess: () => {
      notify({ revoke: 'Sessions revoked', delete: 'User deleted', suspend: 'User suspended', resume: 'User resumed', deactivate: 'User deactivated' }[action?.type ?? 'deactivate'])
      setAction(null)
      void cache.invalidateQueries({ queryKey: ['identity'] })
    },
  })
  const setLevel = useMutation({
    mutationFn: async ({ id, level }: { id: number; level: number }) => {
      await initializeCsrf()
      return apiRequest('/api/v1/identity/users/' + id, { method: 'PATCH', body: JSON.stringify({ level }) })
    },
    onSuccess: () => { notify('Level changed'); void cache.invalidateQueries({ queryKey: ['identity'] }) },
    onError: error => { notify(errorText(error)); void cache.invalidateQueries({ queryKey: ['identity'] }) },
  })
  const setQueue = useMutation({
    mutationFn: async ({ id, receives }: { id: number; receives: boolean }) => {
      await initializeCsrf()
      return apiRequest('/api/v1/identity/users/' + id, { method: 'PATCH', body: JSON.stringify({ receives_queue_calls: receives }) })
    },
    onSuccess: () => { notify('Queue setting changed'); void cache.invalidateQueries({ queryKey: ['identity'] }) },
    onError: error => { notify(errorText(error)); void cache.invalidateQueries({ queryKey: ['identity'] }) },
  })
  // Only levels below the actor's own can be handed out, and only to people below the actor's level; the server enforces the same.
  const ceiling = session?.role === 'super_admin' ? 7 : (session?.level ?? 1) - 1
  const levelEditable = (r: PlatformUser) => canManage && r.active && r.id !== session?.id && r.role !== 'super_admin' && !!r.level && r.level <= ceiling
  if (detail !== null) return <UserDetail id={detail} onBack={() => setDetail(null)} />
  return (
    <section className="outbound-register">
      <PageHeader
        title="Users"
        description="Manage user profiles, platform roles and access to the selected organization."
      >
        <Button onClick={()=>void query.refetch()} disabled={query.isFetching}>Refresh</Button>
        <Button disabled={exportUsers.isPending} onClick={()=>exportUsers.mutate()}>Export CSV (current filters)</Button>
        {canCreate && (
          <Button variant="primary" onClick={() => setEditor('create')}>
            <Plus />
            Add user
          </Button>
        )}
      </PageHeader>
      {query.isSuccess && (
        <RegisterSummary
          metrics={[
            { label: filterString ? 'Matching accounts' : 'Platform accounts', value: query.data.meta.total ?? rows.length },
            { label: 'Suspended on this page', value: rows.filter((row) => row.status === 'suspended').length },
            { label: 'Two-factor on this page', value: rows.filter((row) => row.two_factor).length },
          ]}
        />
      )}
      <UserFilterBar value={filters} onChange={changeFilters} />
      {query.isLoading ? (
        <Skeleton />
      ) : query.isError ? (
        <ErrorState message={errorText(query.error)} retry={() => void query.refetch()} />
      ) : (
        <DataTable
          title="Users" className="outbound-table" actionLabel={row=>row.name}
          searchable={false}
          serverPage={{ page, size, total: query.data?.meta.total ?? 0, change: setPage, resize: (next) => { setSize(next); setPage(1) }, busy: query.isFetching }}
          register={{recordName:'user',emptyDescription:'Add a local user account and assign workspace access from its Access tab.'}}
          rows={rows}
          rowId={(r) => r.id}
          columns={[
            { id: 'name', label: 'Name', value: (r) => r.name, render: (r) => <button type="button" className="link-button" onClick={() => setDetail(r.id)}>{r.name}</button> },
            { id: 'email', label: 'Email', value: (r) => r.email },
            { id: 'role', label: 'Role', value: platformRoleLabel,
              render: (r) => <>{platformRoleLabel(r)} {r.restricted_access && <Status>Restricted access</Status>}</> },
            { id: 'campaigns', label: 'Campaigns',
              value: (r) => r.role === 'super_admin' ? 'All campaigns' : (campaignAssignments.data ?? []).filter((a) => a.user_id === r.id).map((a) => a.campaign_name).join(', '),
              render: (r) => <CampaignsCell user={r} assignments={campaignAssignments.data} /> },
            {
              id: 'level', label: 'Level',
              value: (r) => String(r.level ?? ''),
              render: (r) => levelEditable(r) ? (
                <select aria-label={'Level for ' + r.name} value={r.level} disabled={setLevel.isPending && setLevel.variables?.id === r.id}
                  onChange={event => setLevel.mutate({ id: r.id, level: Number(event.target.value) })}>
                  {levelNames.slice(0, ceiling).map((name, index) => <option key={name} value={index + 1}>{mode === 'vicidial' ? index + 1 : (index + 1) + ' · ' + name}</option>)}
                </select>
              ) : (r.level ? (mode === 'vicidial' ? String(r.level) : r.level + ' · ' + (r.level_name ?? levelNames[r.level - 1])) : '—'),
            },
            { id: 'dids', label: 'DID', value: (r) => (r.dids ?? []).map(item => item.name + ' ' + item.number).join(', '),
              render: (r) => r.dids?.length ? <span>{r.dids.map(item => <span key={item.id} className="block" title={item.via === 'group' ? 'From the user group' : 'Routed to the extension'}><strong>{item.name}</strong> <span className="text-muted">{item.number}</span></span>)}</span> : <span className="text-muted">No DID</span> },
            { id: 'queue', label: 'Queue calls', value: (r) => (r.receives_queue_calls === false ? '0' : '1'),
              render: (r) => canManage && r.active && r.role !== 'super_admin' ? (
                <select aria-label={'Queue calls for ' + r.name} title="1 = receives queue calls, 0 = does not" value={r.receives_queue_calls === false ? '0' : '1'}
                  disabled={setQueue.isPending && setQueue.variables?.id === r.id}
                  onChange={event => setQueue.mutate({ id: r.id, receives: event.target.value === '1' })}>
                  <option value="1">1</option><option value="0">0</option>
                </select>
              ) : (r.receives_queue_calls === false ? '0' : '1') },
            { id: 'twofactor', label: 'Two-factor', value: (r) => (r.two_factor ? 'On' : 'Off') },
            { id: 'lastlogin', label: 'Last sign-in', value: (r) => r.last_login_at ?? '', render: (r) => (r.last_login_at ? new Date(r.last_login_at).toLocaleString() : 'Never') },
            { id: 'workspaces', label: 'Workspace · group', value: (r) => (r.memberships ?? []).map((m) => m.organization + (m.team ? ' · ' + m.team : '')).join(', ') },
            {
              id: 'active',
              label: 'Status',
              value: (r) => statusOf(r),
              render: (r) => (
                <Status tone={statusOf(r) === 'active' ? 'good' : 'neutral'}>{{ active: 'Active', inactive: 'Inactive', suspended: 'Suspended' }[statusOf(r)]}</Status>
              ),
            },
          ]}
          actions={
            canManage || canRevoke
              ? (r) => (
                  <>
                    <Button onClick={() => setDetail(r.id)}>Details</Button>
                    {canManage && r.active && <Button onClick={() => setEditor(r)}>Edit</Button>}
                    {r.active && canRevoke && (
                      <Button
                        onClick={() => {
                          perform.reset()
                          setAction({ user: r, type: 'revoke' })
                        }}
                      >
                        Revoke sessions
                      </Button>
                    )}
                    {r.active && canManage && r.id !== session?.id && r.role !== 'super_admin' && (
                      <Button
                        onClick={() => {
                          perform.reset()
                          setAction({ user: r, type: 'deactivate' })
                        }}
                      >
                        Deactivate
                      </Button>
                    )}
                    {canManage && r.active && r.id !== session?.id && r.role !== 'super_admin' && (
                      <Button onClick={() => { perform.reset(); setAction({ user: r, type: r.status === 'suspended' ? 'resume' : 'suspend' }) }}>
                        {r.status === 'suspended' ? 'Resume' : 'Suspend'}
                      </Button>
                    )}
                    <Button onClick={() => setHistory(r)}>Login history</Button>
                    {canManage && r.id !== session?.id && r.role !== 'super_admin' && (
                      <Button
                        variant="danger"
                        onClick={() => {
                          perform.reset()
                          setAction({ user: r, type: 'delete' })
                        }}
                      >
                        Delete
                      </Button>
                    )}
                  </>
                )
              : undefined
          }
        />
      )}
      {editor !== null && (
        <UserEditor
          user={editor === 'create' ? null : editor}
          onClose={() => setEditor(null)}
          onSaved={() => {
            setEditor(null)
            notify('User saved')
            void cache.invalidateQueries({ queryKey: ['identity'] })
          }}
        />
      )}
      {history && <LoginHistoryModal user={history} onClose={() => setHistory(null)} />}
      {action && (
        <Modal
          title={{ deactivate: 'Deactivate account?', delete: 'Delete user?', revoke: 'Revoke sessions?', suspend: 'Suspend account?', resume: 'Resume account?' }[action.type]}
          onClose={() => {
            if (!perform.isPending) setAction(null)
          }}
        >
          <p>
            {action.user.name}{' '}
            {action.type === 'suspend'
              ? 'cannot sign in and is signed out now. You can resume the account later.'
              : action.type === 'resume'
                ? 'can sign in again.'
                : action.type === 'deactivate'
              ? 'will lose access to this workspace.'
              : action.type === 'delete'
                ? 'will be removed from the user list and lose access, workspaces and campaigns. The email address can be used again. Call history keeps the name. This cannot be undone.'
                : 'will need to sign in again.'}
          </p>
          <SaveError error={perform.error} />
          <div className="actions">
            <Button variant="danger" disabled={perform.isPending} onClick={() => perform.mutate()}>
              Confirm
            </Button>
            <Button onClick={() => setAction(null)} disabled={perform.isPending}>
              Cancel
            </Button>
          </div>
        </Modal>
      )}
    </section>
  )
}
export function AuditPage() {
  const query = useRecords<Audit>('audit', '/api/v1/identity/audit')
  const rows = query.data?.pages.flatMap((p) => p.data) ?? []
  return (
    <>
      <PageHeader
        title="Admin Change Log"
        description="Recorded platform identity actions and their request IDs."
      />
      {query.isLoading ? (
        <Skeleton />
      ) : query.isError ? (
        <ErrorState message={errorText(query.error)} retry={() => void query.refetch()} />
      ) : (
        <DataTable
          title="Audit events" date={(r) => r.created_at}
          rows={rows}
          rowId={(r) => r.id}
          columns={[
            {
              id: 'time',
              label: 'Time',
              value: (r) => r.created_at,
              render: (r) => <time dateTime={r.created_at}>{new Date(r.created_at).toLocaleString()}</time>,
            },
            { id: 'action', label: 'Action', value: (r) => r.action },
            { id: 'actor', label: 'Actor ID', value: (r) => r.actor_id ?? 'System' },
            { id: 'scope', label: 'Scope', value: (r) => r.scope },
            { id: 'resource', label: 'Resource', value: (r) => r.resource_id ?? '—' },
            {
              id: 'id',
              label: 'Request ID',
              value: (r) => r.request_id,
              render: (r) => <code>{r.request_id}</code>,
            },
          ]}
        />
      )}
      {query.hasNextPage && (
        <Button disabled={query.isFetchingNextPage} onClick={() => void query.fetchNextPage()}>
          Load more events ({rows.length} of {query.data?.pages[0]?.meta.total})
        </Button>
      )}
    </>
  )
}
