# User pipeline: how to create Super Admins, Admins and Agents

This is the order of work for adding people to the dialer, and what each step needs. All screens are under **Users**.

## Rules that apply to everyone

- The email must end with `@goconnectivo.com` and be unused.
- The password must meet the minimum length in System Settings (never below 8, at most 72 bytes).
- A **level** (1 to 9) is a label and a ceiling for who may manage whom. It grants nothing by itself. Only a Super Admin may set any level; everyone else may only choose a level **below their own**.
- Every create, role change, suspend and campaign change is written to the audit log.
- A user can only be seen and changed inside workspaces where the person doing it is a member.

| Level | Name |
|---|---|
| 1 | Outbound Agent |
| 2 | Inbound Agent |
| 3 | Closer / Verifier |
| 4 | Team Leader |
| 5 | Supervisor |
| 6 | Campaign Manager |
| 7 | Operations Manager |
| 8 | Administrator |
| 9 | Super Admin |

## Who can create whom

| Creator | Can create |
|---|---|
| Super Admin | Super Admin, Admin, Agent, custom roles (everything) |
| Admin with `identity.users.manage` | Admin, Agent, custom roles (not a Super Admin) |
| Admin with only `identity.users.create_custom` | Agent and custom roles only |
| Agent, custom role | Nobody |

## Pipeline A: Super Admin (platform owner)

1. Sign in as an existing Super Admin.
2. **Users, New user**: name, `@goconnectivo.com` email, password, role **Super Admin**, level 9.
3. No workspace, extension or campaign is needed. A Super Admin sees every workspace and every campaign.
4. Turn on two-factor sign-in for the new account and keep at least two Super Admins.

## Pipeline B: Admin (operator)

1. Sign in as a Super Admin (an Admin cannot create another Admin unless given `identity.users.manage`).
2. **Users, New user**: role **Admin**, a level up to 8.
3. Open the user's **Access** tab and attach the workspace(s) the Admin should manage.
4. If this Admin should create agents, make sure the role carries `identity.users.create_custom`.

## Pipeline C: Agent (full agent desk)

1. Prepare the workspace first, once:
   - **User groups**: create the group (campaign, active, call routing, DID numbers).
   - **Extensions**: make sure a free softphone extension exists (for example 1002).
   - **Campaigns**: make sure the campaign exists and has its **Dispositions** (a disposition can serve several campaigns with "Also available to campaigns").
2. **Users, New user**: role **Agent**, a level (1 Outbound Agent, 2 Inbound Agent, and so on), the **workspace**, the **user group** and, if wanted, a free **extension**.
3. Open the user's **Access** tab, choose the **campaigns**, and press **Save campaign access**. An agent only sees dispositions and leads of the campaigns they are assigned to.
4. In the **Users** table set **Queue calls** to 1 if the agent should receive waiting queue calls.
5. The agent signs in, opens the web phone and checks the header shows **Browser phone: connected**. The monitoring screen then shows the agent as **READY**, **RINGING** while a call rings, **INCALL** once answered and **DISPO** during wrap-up.

## Pipeline D: Softphone-only user (custom role)

1. **Roles**: create a custom role from the permission catalog (for example only `softphone.read`).
2. **Users, New user**: choose the custom role and the workspace; add the extension.
3. Assign campaigns on the **Access** tab. The person gets the web phone only.

## After creation (checklist)

- Workspace membership shown in the Users table.
- Extension assigned and **Browser phone: connected** after first sign-in.
- Campaign(s) assigned, dispositions visible on the wrap-up screen.
- Level and role correct in the audit log.
- To remove someone: **Suspend** (ends their API keys and sessions) rather than delete.
