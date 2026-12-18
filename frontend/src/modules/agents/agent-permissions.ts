export const dialerPermissions = [
  ['manual_dial', 'Manual dial', 'Start an outbound simulated call.'],
  ['inbound_calls', 'Incoming calls', 'Receive and answer a simulated call.'],
  ['transfer', 'Transfer', 'Transfer a connected simulated call.'],
  ['hangup', 'Hang up', 'End or decline a simulated call from the Softphone.'],
  ['pause', 'Pause', 'Pause availability for new calls.'],
  ['callback_disposition', 'Callback disposition', 'Mark a saved call as callback requested.'],
  ['threeway', 'Three-way calling', 'Start a warm transfer and join all three parties.'],
  ['record', 'Recording controls', 'Pause and resume the recording of the current call.'],
  ['call_history', 'My call history', 'Read personal call history in the current workspace.'],
] as const

export type DialerPermission = (typeof dialerPermissions)[number][0]
export type AgentAction = Extract<DialerPermission, 'manual_dial' | 'inbound_calls' | 'transfer' | 'hangup'>
export type AgentState = {
  mode: 'simulation'
  paused: boolean
  group: { id: number; name: string } | null
  permissions: DialerPermission[]
  campaigns?: { id: number; name: string }[]
}

export const agentPortalPath = (orgId: number) => `/api/v1/organizations/${orgId}/agent-portal`
