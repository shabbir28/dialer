export type ChatMessage = { type: 'message'; id: number; role: 'user' | 'assistant'; content: string; at: string }
export type ChatAction = {
  type: 'action'; id: string; summary: string; method: 'POST' | 'PUT' | 'PATCH' | 'DELETE'; path: string; needs_password?: boolean
  status: 'pending' | 'running' | 'done' | 'failed' | 'cancelled'; note: string | null; at: string
}
export type ChatItem = ChatMessage | ChatAction
export type Conversation = { id: number; title: string; items: ChatItem[] }
export type Turn = Conversation & { notice: string | null }
export type ConversationList = { configured: boolean; conversations: { id: number; title: string; updated_at: string }[] }
