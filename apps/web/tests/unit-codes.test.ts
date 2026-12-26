import { createHash } from 'node:crypto'
import { expect, test } from 'vitest'
import unitCodes from '~/data/unitCodes.json'

test('suggests the same codes as the server accepts', () => {
  const codes = Object.keys(unitCodes).sort()

  // The same digest is in apps/api/tests/Unit/UnitCodesTest.php. Change both lists together, and then both digests.
  expect(codes).toHaveLength(2163)
  expect(createHash('sha256').update(codes.join(',')).digest('hex')).toBe('fdc0dba2587ee7590f565d075601b579352df112ac4b4c51381132447babb426')
})

test('every code has a clean name', () => {
  expect(unitCodes).toMatchObject({ C62: 'one', KGM: 'kilogram', HUR: 'hour', GT: 'gross ton' })
  expect(Object.values(unitCodes).filter(name => !name || name !== name.trim() || /\s{2}|[\n\tÂ]/.test(name))).toEqual([])
})
