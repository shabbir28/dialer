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

export function pageRows<T>(rows: T[], requested: number, size: number) {
  const last = Math.max(1, Math.ceil(rows.length / size))
  const page = Math.min(last, Math.max(1, requested))
  return { rows: rows.slice((page - 1) * size, page * size), page, last }
}
