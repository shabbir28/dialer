import type { ComponentType } from 'react'
import type { LucideIcon } from 'lucide-react'
import {
  IconAddressBook, IconAdjustmentsHorizontal, IconWaveSine, IconAntenna, IconArrowsExchange, IconBan, IconCalendarTime,
  IconChartBar, IconCode, IconDeviceLaptop, IconFilter, IconFingerprint, IconForms, IconGauge, IconGitFork,
  IconHash, IconHeartHandshake, IconHeartRateMonitor, IconIdBadge2, IconKey, IconLock, IconListCheck, IconListDetails,
  IconLogin, IconMicrophone, IconMusic, IconNetwork, IconPhone, IconPhoneCall, IconPhoneIncoming,
  IconPhoneOff, IconPhoneOutgoing, IconPlayerPause, IconPlugConnected, IconRoute, IconScript, IconSettings,
  IconShare, IconShieldCheck, IconSpeakerphone, IconStack2, IconUserCog, IconUserSearch, IconUsers,
  IconUsersGroup, IconWaveform, IconHeadphones, IconClipboardCheck, IconActivity, IconClock, IconServer, IconHeadset, IconCalendarEvent, IconLayoutDashboard, IconHistory, IconSparkles, IconDeviceDesktop,
  IconBuildingSkyscraper, IconMessageCircle, IconRobot, IconClockHour4, IconSitemap, IconCurrencyDollar, IconBroadcast, IconSettingsCog,
} from '@tabler/icons-react'

type TablerIcon = ComponentType<{ size?: number | string; stroke?: number; 'aria-hidden'?: boolean | 'true' }>
type Entry = { icon: TablerIcon }

/** One outline icon per destination. Icons inherit the current navigation state. */
const destinations: Record<string, Entry> = {
  '/': { icon: IconLayoutDashboard },
  '/assistant': { icon: IconSparkles },
  '/reports': { icon: IconChartBar },
  '/call-history': { icon: IconHistory },
  '/monitoring': { icon: IconAntenna },
  '/report-system-summary': { icon: IconActivity },
  '/report-user-stats': { icon: IconChartBar },
  '/report-calls-by-day': { icon: IconCalendarTime },
  '/report-calls-by-hour': { icon: IconClock },
  '/report-dispositions': { icon: IconListCheck },
  '/report-server-health': { icon: IconServer },
  '/recordings': { icon: IconHeadphones },
  '/qa-reviews': { icon: IconClipboardCheck },
  '/callbacks': { icon: IconCalendarEvent },
  '/servers': { icon: IconServer },
  '/agents': { icon: IconHeadset },
  '/time-clock': { icon: IconClockHour4 },
  '/compliance': { icon: IconShieldCheck },
  '/routing': { icon: IconRoute },
  '/dialing': { icon: IconPhoneCall },
  '/billing': { icon: IconCurrencyDollar },
  '/integrations': { icon: IconPlugConnected },
  '/system': { icon: IconSettingsCog },
  '/provider': { icon: IconBroadcast },
  '/organizations': { icon: IconBuildingSkyscraper },
  '/organization-structure': { icon: IconSitemap },
  '/vicidial': { icon: IconDeviceDesktop },
  '/campaigns': { icon: IconSpeakerphone },
  '/state-call-times': { icon: IconClock },
  '/dialing-aids': { icon: IconPhoneCall },
  '/search-lead': { icon: IconUserSearch },
  '/lead-vendors': { icon: IconHeartHandshake },
  '/dialer-settings': { icon: IconAdjustmentsHorizontal },
  '/amd': { icon: IconWaveSine },
  '/messages': { icon: IconMessageCircle },
  '/leads': { icon: IconAddressBook },
  '/dnc': { icon: IconPhoneOff },
  '/blacklist': { icon: IconBan },
  '/caller-id-sources': { icon: IconIdBadge2 },
  '/transfer-destinations': { icon: IconArrowsExchange },
  '/remote-agents': { icon: IconDeviceLaptop },
  '/remote-agent-lines': { icon: IconDeviceLaptop },
  '/carriers': { icon: IconNetwork },
  '/sip-profiles': { icon: IconPlugConnected },
  '/load-balancing': { icon: IconShare },
  '/dialplan-entries': { icon: IconGitFork },
  '/phones': { icon: IconPhoneCall },
  '/numbers': { icon: IconHash },
  '/dids': { icon: IconHash },
  '/ivr': { icon: IconRoute },
  '/call-menus': { icon: IconRoute },
  '/filter-phone-groups': { icon: IconFilter },
  '/queues': { icon: IconStack2 },
  '/in-groups': { icon: IconStack2 },
  '/conferences': { icon: IconUsers },
  '/voicemail': { icon: IconMicrophone },
  '/identity/users': { icon: IconUserCog },
  '/roles': { icon: IconShieldCheck },
  '/api-keys': { icon: IconKey },
  '/security': { icon: IconLock },
  '/user-groups': { icon: IconUsersGroup },
  '/audio-library': { icon: IconMusic },
  '/soundboards': { icon: IconWaveform },
  '/time-conditions': { icon: IconCalendarTime },
  '/agent-scripts': { icon: IconScript },
  '/scripts': { icon: IconScript },
  '/disposition-codes': { icon: IconListCheck },
  '/pause-codes': { icon: IconPlayerPause },
  '/custom-fields': { icon: IconForms },
  '/filters': { icon: IconFilter },
  '/call-times': { icon: IconCalendarTime },
  '/admin-phones': { icon: IconPhone },
  '/admin-carriers': { icon: IconNetwork },
  '/admin-servers': { icon: IconStack2 },
  '/admin-system-settings': { icon: IconSettings },
  '/admin-shifts': { icon: IconCalendarTime },
  '/admin-conf-templates': { icon: IconCode },
  '/admin-conferences': { icon: IconUsersGroup },
  '/admin-screen-labels': { icon: IconForms },
  '/admin-screen-colors': { icon: IconAdjustmentsHorizontal },
  '/admin-system-statuses': { icon: IconListCheck },
  '/admin-status-groups': { icon: IconListDetails },
  '/admin-cid-groups': { icon: IconIdBadge2 },
  '/admin-voicemail': { icon: IconMicrophone },
  '/admin-music-on-hold': { icon: IconMusic },
  '/admin-vm-message-groups': { icon: IconWaveform },
  '/admin-settings-containers': { icon: IconStack2 },
  '/admin-ip-lists': { icon: IconShieldCheck },
  '/admin-queue-groups': { icon: IconGitFork },
  '/admin-phone-aliases': { icon: IconPhone },
  '/admin-group-aliases': { icon: IconGitFork },
  '/dial-settings': { icon: IconAdjustmentsHorizontal },
  '/softphone': { icon: IconPhone },
  '/platform-settings': { icon: IconAdjustmentsHorizontal },
  '/global-settings': { icon: IconAdjustmentsHorizontal },
  '/foundation': { icon: IconHeartRateMonitor },
  '/sign-in': { icon: IconLogin },
}

const groups: Record<string, Entry> = {
  Lists: { icon: IconListDetails },
  Bots: { icon: IconRobot },
  Outbound: { icon: IconPhoneOutgoing },
  Inbound: { icon: IconPhoneIncoming },
  Access: { icon: IconFingerprint },
  Settings: { icon: IconSettings },
  Dashboard: { icon: IconLayoutDashboard },
  'AI Assistant': { icon: IconSparkles },
  'Live Monitoring': { icon: IconAntenna },
  Campaigns: { icon: IconSpeakerphone },
  Admin: { icon: IconGauge },
  Reports: { icon: IconChartBar },
}

/** Every menu icon sits on the same tinted tile; an entry with no colour of its own gets a steady one from its name. */
const tones = ['#349daf', '#4f7cf0', '#8b6cf0', '#2fb67c', '#e5588f', '#e0a030', '#1fb5d4', '#6366f1', '#e5584f']
const toneFor = (key: string): string => tones[[...key].reduce((sum, ch) => (sum * 31 + ch.charCodeAt(0)) >>> 0, 7) % tones.length]!

function Tile({ entry, size, name }: { entry: Entry; size: number; name: string }) {
  const Icon = entry.icon
  return <span className="nav-tile" data-tone="" style={{ '--tile': toneFor(name) } as React.CSSProperties}><Icon size={size} stroke={1.5} aria-hidden="true" /></span>
}

function FallbackTile({ icon: Icon, name }: { icon: LucideIcon; name: string }) {
  return <span className="nav-tile" data-tone="" style={{ '--tile': toneFor(name) } as React.CSSProperties}><Icon size={19} aria-hidden="true" /></span>
}

export function DestinationIcon({ path, fallback }: { path: string; fallback: LucideIcon }) {
  const entry = destinations[path]
  if (!entry) return <FallbackTile icon={fallback} name={path} />
  return <Tile entry={entry} size={19} name={path} />
}

export function GroupIcon({ group, fallback }: { group: string; fallback: LucideIcon }) {
  const entry = groups[group]
  if (!entry) return <FallbackTile icon={fallback} name={group} />
  return <Tile entry={entry} size={19} name={group} />
}
