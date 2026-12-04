export type MenuDigits = { routes: Record<string,string>; fallback: string }
type Node = { key:string; type:string; choices?: { digit:string; to:string }[]; fallback?:string; destination_id?:number }
type Graph = { entry:string; nodes: Node[] }

export function menuGraph({routes,fallback}: MenuDigits): Graph {
  const choices = Object.entries(routes).filter(([,queue]) => queue)
  const destinations = new Set([...choices.map(([,queue]) => queue), fallback].filter(Boolean))
  return {entry:'menu',nodes:[
    {key:'menu',type:'menu',choices:choices.map(([digit,queue])=>({digit,to:'queue_'+queue})),fallback:fallback?'queue_'+fallback:'finish'},
    ...Array.from(destinations, queue=>({key:'queue_'+queue,type:'queue',destination_id:Number(queue)})),
    ...(fallback ? [] : [{key:'finish',type:'stop'}]),
  ]}
}

// Existing multi-level menus stay in their original graph editor.
export function readMenu(graph: unknown): MenuDigits | null {
  if (!graph || typeof graph !== 'object' || !('nodes' in graph) || !Array.isArray(graph.nodes) || !('entry' in graph)) return null
  const nodes = graph.nodes as Node[]
  const menu = nodes.find(n => n.key === graph.entry)
  if (menu?.type !== 'menu' || !menu.choices || nodes.some(n=>n!==menu && !['queue','stop'].includes(n.type))) return null
  const routes: Record<string,string> = {}
  for (const choice of menu.choices) {
    const target = nodes.find(n=>n.key===choice.to)
    if (target?.type !== 'queue' || !target.destination_id) return null
    routes[choice.digit] = String(target.destination_id)
  }
  const target = nodes.find(n=>n.key===menu.fallback)
  return target ? {routes,fallback:target.type==='queue'?String(target.destination_id):''} : null
}
