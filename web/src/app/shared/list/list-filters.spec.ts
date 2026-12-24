// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  activeFilterChips,
  filterValues,
  idValues,
  invertedRange,
  joinValues,
  patchFilters,
  rangeKey,
  rangeParams,
  refusedFilterOf,
  toggleValue,
  validRangeValue,
} from './list-filters';
import type { ListDescriptor, ListFilterValues } from './list-types';

const descriptor: ListDescriptor<{ id: string }> = {
  id: 'docs',
  rowId: (row) => row.id,
  columns: [{ id: 'id', label: 'x', value: (row) => row.id }],
  filters: [
    {
      id: 'status',
      label: 'f.status',
      multiple: true,
      value: () => null,
      options: [
        { value: 'draft', label: 'statuses.draft' },
        { value: 'overdue', label: 'statuses.overdue' },
      ],
    },
  ],
  ranges: [
    { id: 'issueDate', label: 'f.issued', kind: 'day' },
    { id: 'totalGross', label: 'f.total', kind: 'amount' },
  ],
  picks: [{ id: 'customer', label: 'f.customer' }],
};

describe('the values of one filter', () => {
  it('are a comma list in the one string a list query keeps for each filter', () => {
    expect(filterValues('draft,overdue')).toEqual(['draft', 'overdue']);
    expect(filterValues('draft')).toEqual(['draft']);
    expect(filterValues('')).toEqual([]);
    expect(filterValues(undefined)).toEqual([]);
    expect(filterValues('draft,,overdue,')).toEqual(['draft', 'overdue']);
    expect(joinValues(['draft', 'overdue'])).toBe('draft,overdue');
  });

  it('are added once and taken out when chosen again', () => {
    expect(toggleValue(undefined, 'draft')).toBe('draft');
    expect(toggleValue('draft', 'overdue')).toBe('draft,overdue');
    expect(toggleValue('draft,overdue', 'draft')).toBe('overdue');
    expect(toggleValue('draft', 'draft')).toBe('');
  });
});

describe('the interval filters', () => {
  it('keep each end under its own key', () => {
    expect(rangeKey('issueDate', 'from')).toBe('issueDate.from');
    expect(rangeKey('totalGross', 'max')).toBe('totalGross.max');
  });

  it('take a real day or a plain amount and nothing else', () => {
    expect(validRangeValue('day', '2026-10-06')).toBe(true);
    expect(validRangeValue('day', '2026-02-30')).toBe(false);
    expect(validRangeValue('day', '06/10/2026')).toBe(false);
    expect(validRangeValue('amount', '1250.5')).toBe(true);
    expect(validRangeValue('amount', '0')).toBe(true);
    expect(validRangeValue('amount', '1,5')).toBe(false);
    expect(validRangeValue('amount', '-1')).toBe(false);
    expect(validRangeValue('amount', '1e3')).toBe(false);
  });

  // The API refuses an inverted interval as a whole, which the list showed as its own failure (audit 2026-10-06, T-2).
  it('are asked for when valid and in order, an inverted pair left out whole', () => {
    const ranges = [
      { id: 'issueDate', kind: 'day' as const },
      { id: 'totalGross', kind: 'amount' as const },
    ];
    expect(
      rangeParams(
        { 'issueDate.from': '2026-03-15', 'issueDate.to': '2026-03-01', 'totalGross.min': '900' },
        ranges,
      ),
    ).toEqual({ 'totalGross.min': '900' });
    expect(
      rangeParams(
        {
          'issueDate.from': '2026-03-01',
          'issueDate.to': '2026-03-01',
          'totalGross.min': '900',
          'totalGross.max': '1000.5',
        },
        ranges,
      ),
    ).toEqual({
      'issueDate.from': '2026-03-01',
      'issueDate.to': '2026-03-01',
      'totalGross.min': '900',
      'totalGross.max': '1000.5',
    });
    expect(rangeParams({ 'totalGross.min': '1000.5', 'totalGross.max': '900' }, ranges)).toEqual(
      {},
    );
    expect(rangeParams({ 'issueDate.from': '2026-0' }, ranges)).toEqual({});

    expect(invertedRange({ 'totalGross.min': '1000.5', 'totalGross.max': '900' }, ranges[1]!)).toBe(
      true,
    );
    expect(invertedRange({ 'totalGross.min': '99.99', 'totalGross.max': '100' }, ranges[1]!)).toBe(
      false,
    );
    expect(invertedRange({ 'totalGross.min': '100' }, ranges[1]!)).toBe(false);
  });
});

describe('the records a list is narrowed to', () => {
  it('are asked for by id, anything that is not one left out as an unknown facet value is', () => {
    expect(
      idValues('01a11304-e8c9-75fd-a04c-ec517b121292,nope,01A11304-E8C9-75FD-A04C-EC517B121293'),
    ).toEqual(['01a11304-e8c9-75fd-a04c-ec517b121292', '01A11304-E8C9-75FD-A04C-EC517B121293']);
    expect(idValues(undefined)).toEqual([]);
  });
});

describe('patchFilters', () => {
  it('sets the keys given and drops the ones given as null or empty', () => {
    expect(
      patchFilters({ status: 'draft', 'issueDate.from': '2026-10-01' }, { status: null }),
    ).toEqual({
      'issueDate.from': '2026-10-01',
    });
    expect(patchFilters({}, { status: 'draft,overdue', customer: '' })).toEqual({
      status: 'draft,overdue',
    });
  });
});

describe('the chips of what is filtered', () => {
  const names = { c1: 'Carthage Conseil' };

  it('are one per chosen value of a facet, so each can be taken out alone', () => {
    const chips = activeFilterChips(descriptor, { status: 'draft,overdue' }, names);
    expect(
      chips.map((chip) => [chip.labelKey, chip.valueKey ?? chip.valueText, chip.remove]),
    ).toEqual([
      ['f.status', 'statuses.draft', { status: 'overdue' }],
      ['f.status', 'statuses.overdue', { status: 'draft' }],
    ]);
  });

  it('are one per interval, said with its ends, and taken out together', () => {
    const chips = activeFilterChips(
      descriptor,
      { 'issueDate.from': '2026-10-01', 'issueDate.to': '2026-10-31' },
      names,
    );
    expect(chips).toHaveLength(1);
    expect(chips[0]).toMatchObject({
      labelKey: 'f.issued',
      kind: 'range',
      from: '2026-10-01',
      to: '2026-10-31',
      remove: { 'issueDate.from': null, 'issueDate.to': null },
    });
    const open = activeFilterChips(descriptor, { 'totalGross.min': '100' }, names);
    expect(open[0]).toMatchObject({ kind: 'range', from: '100', to: null });
  });

  it('say an interval the list leaves out, its end before its start, and stay to be taken out', () => {
    const chip = (filters: ListFilterValues) => activeFilterChips(descriptor, filters, names)[0];

    expect(chip({ 'issueDate.from': '2026-12-20', 'issueDate.to': '2026-12-01' })).toMatchObject({
      inverted: true,
      remove: { 'issueDate.from': null, 'issueDate.to': null },
    });
    expect(chip({ 'totalGross.min': '100', 'totalGross.max': '20' }).inverted).toBe(true);
    expect(chip({ 'issueDate.from': '2026-12-01', 'issueDate.to': '2026-12-20' }).inverted).toBe(
      false,
    );
    expect(chip({ 'issueDate.from': '2026-12-20' }).inverted).toBe(false);
  });

  it('are one per picked record, named when the name is known and by the id until it is', () => {
    const chips = activeFilterChips(descriptor, { customer: 'c1,c2' }, names);
    expect(chips.map((chip) => [chip.valueText, chip.remove])).toEqual([
      ['Carthage Conseil', { customer: 'c2' }],
      ['c2', { customer: 'c1' }],
    ]);
  });

  it('leave out a filter nobody declared and a value its options no longer offer', () => {
    expect(activeFilterChips(descriptor, { nonsense: 'x', status: 'gone' }, {})).toEqual([]);
  });
});

describe('the filter a read was refused for', () => {
  const aliased: ListDescriptor<{ id: string }> = {
    ...descriptor,
    filters: [{ ...descriptor.filters![0], asked: ['statusCode'] }],
    ranges: [{ id: 'issueDate', label: 'f.issued', kind: 'day', asked: ['issuedOn'] }],
    picks: [{ id: 'customer', label: 'f.customer', asked: ['customerId'] }],
  };

  it('is found by its id, with the keys that take it out of the query', () => {
    expect(refusedFilterOf(descriptor, ['status'])).toEqual({
      label: 'f.status',
      clear: { status: null },
    });
    expect(refusedFilterOf(descriptor, ['issueDate'])).toEqual({
      label: 'f.issued',
      clear: { 'issueDate.from': null, 'issueDate.to': null },
    });
    expect(refusedFilterOf(descriptor, ['totalGross'])).toEqual({
      label: 'f.total',
      clear: { 'totalGross.min': null, 'totalGross.max': null },
    });
    expect(refusedFilterOf(descriptor, ['customer'])).toEqual({
      label: 'f.customer',
      clear: { customer: null },
    });
  });

  it('is found by the parameters it is sent as where the API names it otherwise, then never by its id', () => {
    expect(refusedFilterOf(aliased, ['statusCode'])?.label).toBe('f.status');
    expect(refusedFilterOf(aliased, ['issuedOn'])?.clear).toEqual({
      'issueDate.from': null,
      'issueDate.to': null,
    });
    expect(refusedFilterOf(aliased, ['customerId'])?.label).toBe('f.customer');
    expect(refusedFilterOf(aliased, ['status'])).toBeNull();
  });

  it('is the first the list declares among those named, and none for a name no filter is sent as', () => {
    expect(refusedFilterOf(descriptor, ['nonsense', 'totalGross'])?.label).toBe('f.total');
    expect(refusedFilterOf(descriptor, ['nonsense'])).toBeNull();
    expect(refusedFilterOf(descriptor, [])).toBeNull();
  });
});
