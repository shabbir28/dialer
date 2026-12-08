import {
  ArrowRightLeft, AudioLines, BookOpenCheck, CalendarClock, ChartNoAxesCombined, CirclePause,
  CircleUserRound, ClipboardList, ContactRound, FileSearchCorner, Fingerprint, Gauge, Group,
  Handshake, Hash, HeartPulse, IdCard, KeyRound, Laptop, ListChecks, ListFilter, ListOrdered,
  ListTree, LogIn, Megaphone, MonitorCheck, Music2, Network, NotebookTabs, NotebookText,
  Phone, PhoneCall, PhoneIncoming, PhoneOff, PhoneOutgoing, Regex, Settings2, ShieldBan,
  ShieldUser, SlidersHorizontal, SquareUserRound, TextCursorInput, UsersRound, Voicemail,
  Workflow, ServerCog, GitFork, Cable, type LucideIcon,
} from 'lucide-react'

const destinations: Record<string, LucideIcon> = {
  '/': Gauge,
  '/reports': ChartNoAxesCombined,
  '/campaigns': Megaphone,
  '/search-lead': FileSearchCorner,
  '/lead-vendors': Handshake,
  '/leads': NotebookTabs,
  '/dnc': PhoneOff,
  '/blacklist': ShieldBan,
  '/caller-id-sources': IdCard,
  '/transfer-destinations': ArrowRightLeft,
  '/remote-agents': Laptop,
  '/carriers': Network,
  '/sip-profiles': Cable,
  '/load-balancing': ServerCog,
  '/dialplan-entries': GitFork,
  '/phones': PhoneCall,
  '/numbers': Hash,
  '/ivr': Workflow,
  '/queues': ListOrdered,
  '/conferences': UsersRound,
  '/voicemail': Voicemail,
  '/identity/users': ContactRound,
  '/roles': ShieldUser,
  '/security': ShieldBan,
  '/api-keys': KeyRound,
  '/user-groups': Group,
  '/dial-patterns': Regex,
  '/audio-library': Music2,
  '/soundboards': AudioLines,
  '/time-conditions': CalendarClock,
  '/agent-scripts': NotebookText,
  '/disposition-codes': ListChecks,
  '/pause-codes': CirclePause,
  '/custom-fields': TextCursorInput,
  '/lead-filters': ListFilter,
  '/softphone': Phone,
  '/global-settings': SlidersHorizontal,
  '/foundation': HeartPulse,
  '/sign-in': LogIn,
}

export const groupIcons: Record<string, LucideIcon> = {
  'Lists & DNC': ListTree, Outbound: PhoneOutgoing, Inbound: PhoneIncoming,
  Access: Fingerprint, Settings: Settings2,
  Dashboard: Gauge, 'Live Monitoring': MonitorCheck, Campaigns: Megaphone, Agents: SquareUserRound,
  Users: ContactRound, 'User Groups': Group, Lists: ClipboardList, Scripts: BookOpenCheck,
  Reports: ChartNoAxesCombined, Recordings: AudioLines, Admin: Settings2, Account: CircleUserRound,
}

export function DestinationIcon({ path, fallback }: { path: string; fallback: LucideIcon }) {
  const Icon = destinations[path] ?? fallback
  return <Icon aria-hidden="true" />
}
