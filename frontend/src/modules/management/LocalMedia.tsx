import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react'
import { apiRequest } from '../../workspace-api'
import { Button, ErrorState, Field, Modal, Skeleton } from '../../ui'
import { readWav } from './SettingsEditors'

type Clip = { version: number; audio: string | null }
type ClipGroup = { name: string; clip_ids: number[] }
type Slots = { version: number; clip_ids: number[]; groups: ClipGroup[]; available: { id: number; name: string }[] }

function AudioClip({
  base,
  id,
  writable,
  play = false,
  onSave,
}: {
  base: string
  id: number
  writable: boolean
  play?: boolean
  onSave: () => void
}) {
  const url = base + '/audio-library/' + id + '/clip'
  const query = useQuery({
    queryKey: ['media', url],
    queryFn: ({ signal }) => apiRequest<Clip>(url, { signal }),
  })
  const [file, setFile] = useState<File | null>(null)
  const cache = useQueryClient()
  const save = useMutation({
    mutationFn: async () => {
      if (!file || !query.data) throw new Error('Choose a PCM WAV file.')
      const data = await readWav(file)
      return apiRequest<Clip>(url, {
        method: 'PUT',
        body: JSON.stringify({ expected_version: query.data.data.version, audio: data }),
      })
    },
    onSuccess: (result) => {
      cache.setQueryData(['media', url], result)
      setFile(null)
      onSave()
    },
  })
  if (query.isPending) return <Skeleton />
  if (query.isError) return <ErrorState message={query.error.message} retry={() => void query.refetch()} />
  return (
    <div className="grid gap-3">
      {query.data.data.audio ? (
        <audio
          autoPlay={play}
          key={query.data.data.version}
          controls
          aria-label="Local clip playback"
          src={'data:audio/wav;base64,' + query.data.data.audio}
        />
      ) : (
        <p>No clip attached.</p>
      )}
      {writable && (
        <>
          <Field label="Synthetic audio clip">
            <input
              type="file"
              accept=".wav,audio/wav"
              key={query.data.data.version}
              onChange={(e) => {
                save.reset()
                setFile(e.target.files?.[0] ?? null)
              }}
            />
          </Field>
          <small>PCM WAV · mono or stereo · up to 256 KiB.</small>
          <Button variant="primary" disabled={save.isPending || !file} onClick={() => save.mutate()}>
            Save audio clip
          </Button>
        </>
      )}
      {save.isError && <ErrorState message={save.error.message} retry={() => void query.refetch()} />}
    </div>
  )
}

function Soundboard({
  data,
  base,
  id,
  writable,
  columns,
  onSave,
  auto,
}: {
  data: Slots
  base: string
  id: number
  writable: boolean
  columns: number
  auto: boolean
  onSave: () => void
}) {
  const original = data.groups.length ? data.groups : [{ name:'Clips', clip_ids:data.clip_ids }]
  const [groups, setGroups] = useState(original),
    [groupIndex, setGroupIndex] = useState(0),
    [choice, setChoice] = useState(''),
    [playing, setPlaying] = useState<{ id: number; sequence: number } | null>(null)
  const ids = groups.flatMap(group => group.clip_ids)
  const save = useMutation({
    mutationFn: () =>
      apiRequest(base + '/soundboards/' + id + '/slots', {
        method: 'PUT',
        body: JSON.stringify({ expected_version: data.version, clip_ids: ids, groups }),
      }),
    onSuccess: onSave,
  })
  const available = data.available.filter((c) => !ids.includes(c.id))
  function edit(index: number, next: ClipGroup) {
    setGroups(groups.map((group, n) => n === index ? next : group))
  }
  return (
    <div className="grid gap-3">
      {groups.map((group, index) => <section className="settings-hours-rule" key={index}>
        <div className="settings-preview-tools">
          {writable ? <Field label={'Group name ' + (index + 1)}><input value={group.name} maxLength={64}
            onChange={event => edit(index, {...group, name:event.target.value})}/></Field> : <h3>{group.name}</h3>}
          {writable && groups.length > 1 && <Button aria-label={'Remove group ' + (index + 1)} onClick={() => {
            setGroups(groups.filter((_, n) => n !== index))
            setGroupIndex(0)
          }}><Trash2 size={14}/></Button>}
        </div>
        <div className="soundboard-pads" style={{ gridTemplateColumns: auto ? 'repeat(auto-fit,minmax(100px,1fr))'
          : 'repeat(' + Math.min(Math.max(columns, 1), 8) + ',minmax(0,1fr))' }}>
        {group.clip_ids.map((clip, i) => (
          <div key={clip}>
            <Button onClick={() => setPlaying({ id: clip, sequence: (playing?.sequence ?? 0) + 1 })}>
              {data.available.find((c) => c.id === clip)?.name ?? 'Clip'}
            </Button>
            {writable && (
              <>
                <button
                  type="button"
                  aria-label={'Move pad ' + (i + 1) + ' earlier in group ' + (index + 1)}
                  disabled={i === 0}
                  onClick={() => {
                    const reordered = [...group.clip_ids]
                    reordered.splice(i - 1, 0, ...reordered.splice(i, 1))
                    edit(index, {...group, clip_ids:reordered})
                  }}
                >
                  <ArrowUp size={13}/>
                </button>
                <button type="button" aria-label={'Move pad ' + (i + 1) + ' later in group ' + (index + 1)}
                  disabled={i === group.clip_ids.length - 1} onClick={() => {
                    const reordered = [...group.clip_ids]
                    reordered.splice(i + 1, 0, ...reordered.splice(i, 1))
                    edit(index, {...group, clip_ids:reordered})
                  }}>
                  <ArrowDown size={13}/>
                </button>
                <button
                  type="button"
                  aria-label={'Remove pad ' + (i + 1) + ' from group ' + (index + 1)}
                  onClick={() => edit(index, {...group, clip_ids:group.clip_ids.filter(id => id !== clip)})}
                >
                  Remove
                </button>
              </>
            )}
          </div>
        ))}
        </div>
      </section>)}
      {!ids.length && <p>No clips assigned.</p>}
      {playing && ids.includes(playing.id) && (
        <AudioClip
          play
          key={playing.sequence}
          base={base}
          id={playing.id}
          writable={false}
          onSave={() => {}}
        />
      )}
      {writable && (
        <>
          <div><Button disabled={groups.length>=12} onClick={() => {
            setGroupIndex(groups.length)
            setGroups([...groups, {name:'Group ' + (groups.length + 1), clip_ids:[]}])
          }}><Plus size={14}/> Add group</Button></div>
          {groups.length > 1 && <Field label="Add to group"><select value={groupIndex} onChange={event => setGroupIndex(Number(event.target.value))}>
            {groups.map((group,index) => <option value={index} key={index}>{group.name || 'Group ' + (index + 1)}</option>)}
          </select></Field>}
          <Field label="Available audio clips">
            <select value={choice} onChange={(e) => setChoice(e.target.value)}>
              <option value="">Select a clip</option>
              {available.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </select>
          </Field>
          <div className="flex gap-2">
            <Button
              disabled={!choice || ids.length >= 24}
              onClick={() => {
                const group = groups[groupIndex]!
                edit(groupIndex, {...group, clip_ids:[...group.clip_ids, Number(choice)]})
                setChoice('')
              }}
            >
              Add pad
            </Button>
            <Button
              variant="primary"
              disabled={save.isPending || groups.some(group=>!group.name.trim()) || JSON.stringify(groups) === JSON.stringify(original)}
              onClick={() => save.mutate()}
            >
              Save layout
            </Button>
          </div>
        </>
      )}
      {save.isError && <ErrorState message={save.error.message} />}
    </div>
  )
}

export function LocalMedia({
  kind,
  orgId,
  row,
  writable,
  close,
}: {
  kind: string
  orgId: number
  row: { id: number; name: string; fields: Record<string, string | number> }
  writable: boolean
  close: () => void
}) {
  const cache = useQueryClient(),
    base = '/api/v1/organizations/' + orgId
  const url = base + '/soundboards/' + row.id + '/slots'
  const board = kind === 'soundboards'
  const slots = useQuery({
    queryKey: ['media', url],
    enabled: board,
    queryFn: ({ signal }) => apiRequest<Slots>(url, { signal }),
  })
  async function saved() {
    await cache.invalidateQueries({ queryKey: ['register', base + '/configuration/' + kind] })
    if (board) await slots.refetch()
  }
  return (
    <Modal title={row.name} onClose={close}>
      {board ? (
        slots.isPending ? (
          <Skeleton />
        ) : slots.isError ? (
          <ErrorState message={slots.error.message} retry={() => void slots.refetch()} />
        ) : (
          <Soundboard
            key={slots.data.data.version}
            data={slots.data.data}
            id={row.id}
            base={base}
            columns={Number(row.fields.columns)}
            auto={row.fields.layout === 'Auto'}
            writable={writable}
            onSave={() => void saved()}
          />
        )
      ) : (
        <AudioClip base={base} id={row.id} writable={writable} onSave={() => void saved()} />
      )}
    </Modal>
  )
}
