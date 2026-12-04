export type Direction = 'asc' | 'desc'

export function projectRows<T>(
  rows: T[],
  search: string,
  values: (row: T) => string[],
  sortValue: ((row: T) => string | number) | undefined,
  direction: Direction,
) {
  const query = search.trim().toLowerCase()
  const matching = rows.filter(
    (row) => !query || values(row).some((value) => value.toLowerCase().includes(query)),
  )
  if (sortValue)
    matching.sort((a, b) => {
      const left = sortValue(a),
        right = sortValue(b)
      const cmp =
        typeof left === 'number' && typeof right === 'number'
          ? left - right
          : String(left).localeCompare(String(right), undefined, { numeric: true })
      return direction === 'asc' ? cmp : -cmp
    })
  return matching
}

/** Page buttons to show, with null marking a gap. Long ranges always give seven slots. */
export function pageNumbers(page: number, last: number): (number | null)[] {
  const range = (from: number, to: number) => Array.from({ length: to - from + 1 }, (_, i) => from + i)
  if (last <= 7) return range(1, last)
  if (page <= 4) return [...range(1, 5), null, last]
  if (page >= last - 3) return [1, null, ...range(last - 4, last)]
  return [1, null, page - 1, page, page + 1, null, last]
}

export function pageRows<T>(rows: T[], requested: number, size: number) {
  const last = Math.max(1, Math.ceil(rows.length / size))
  const page = Math.min(last, Math.max(1, requested))
  return { rows: rows.slice((page - 1) * size, page * size), page, last }
}
