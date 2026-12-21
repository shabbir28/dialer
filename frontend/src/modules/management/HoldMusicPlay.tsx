import { useEffect, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Pause, Play } from 'lucide-react'
import { apiRequest, type Envelope } from '../../workspace-api'
import './hold-music.css'

type LibraryRow = { id: number; name: string; fields: { asset_ref?: string } }
type Clip = { version: number; audio: string | null }

// One class plays at a time across the page: starting another row stops this one.
let current: { audio: HTMLAudioElement; owner: number } | null = null
const listeners = new Set<() => void>()
function stopPlayback() {
  if (!current) return
  current.audio.pause()
  current = null
  listeners.forEach((listener) => listener())
}

/** Plays a music on hold class's audio library clips from its row: one clip loops, several play in turn. */
export function HoldMusicPlay({ orgId, classId, name, clips }: { orgId: number; classId: number; name: string; clips: string }) {
  const base = '/api/v1/organizations/' + orgId
  const cache = useQueryClient()
  const library = useQuery({
    queryKey: ['hold-music-library', orgId],
    queryFn: ({ signal }) => apiRequest<LibraryRow[]>(base + '/configuration/audio-library?per_page=100', { signal }),
    staleTime: 60_000,
  })
  const [, rerender] = useState(0)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  useEffect(() => {
    const listener = () => rerender((n) => n + 1)
    listeners.add(listener)
    return () => {
      listeners.delete(listener)
      if (current?.owner === classId) stopPlayback()
    }
  }, [classId])

  const ids = clips.split(',').map((ref) => ref.trim()).filter(Boolean)
    .map((ref) => library.data?.data.find((clip) => clip.fields.asset_ref === ref || clip.name === ref)?.id)
    .filter((id): id is number => id != null)
  const playing = current?.owner === classId

  async function start() {
    stopPlayback()
    setError('')
    setLoading(true)
    const audio = new Audio()
    current = { audio, owner: classId }
    listeners.forEach((listener) => listener())
    let index = 0
    const fail = (reason: unknown) => {
      if (current?.audio === audio) stopPlayback()
      setError(reason instanceof Error ? reason.message : 'This music could not be played.')
    }
    const load = async () => {
      const url = base + '/audio-library/' + ids[index] + '/clip'
      const clip = await cache.fetchQuery({
        queryKey: ['media', url],
        queryFn: () => apiRequest<Clip>(url),
        staleTime: 300_000,
      }) as Envelope<Clip>
      if (current?.audio !== audio) return
      if (!clip.data.audio) throw new Error('This clip has no audio yet.')
      audio.src = 'data:audio/wav;base64,' + clip.data.audio
      await audio.play()
    }
    audio.loop = ids.length === 1
    audio.onended = () => {
      index = (index + 1) % ids.length
      void load().catch(fail)
    }
    try {
      await load()
    } catch (reason) {
      fail(reason)
    } finally {
      setLoading(false)
    }
  }

  const missing = !library.isPending && ids.length === 0
  return (
    <span className="moh-listen">
      <button
        type="button"
        className={'moh-play' + (playing ? ' is-playing' : '')}
        aria-pressed={playing}
        aria-label={(playing ? 'Stop ' : 'Play ') + name}
        title={missing ? 'None of these audio library clips exist' : playing ? 'Stop' : 'Play ' + name}
        disabled={library.isPending || missing || loading}
        onClick={() => (playing ? stopPlayback() : void start())}
      >
        {playing ? <Pause size={14} aria-hidden /> : <Play size={14} aria-hidden />}
        <span>{loading ? 'Loading' : playing ? 'Stop' : 'Play'}</span>
      </button>
      {error && <small className="moh-error" role="alert">{error}</small>}
    </span>
  )
}
