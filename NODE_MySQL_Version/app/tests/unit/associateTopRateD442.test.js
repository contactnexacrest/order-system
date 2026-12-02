'use strict';

/**
 * Owner decision D-442 (2 Dec 2026): keeping the top rate — the year-by-year rule as pure dates.
 * Company ladder 2 / 5 / 7 / 10 % → steps 0..3, top = 3; own ladder 5 / 10 % → top = 1. Target 4 new clients a year.
 * Port of PHP tests/Unit/AssociateTopRateD442Test.php.
 */
const { simulate, addMonths } = require('../../src/services/associateTopRate');

const REACHED = '2027-01-14';
const last = (s) => s.events[s.events.length - 1].text;

describe('D-442 keeping the top rate', () => {
  it('four new clients keep the top rate', () => {
    const s = simulate(3, REACHED, ['2027-02-01', '2027-05-01', '2027-08-01', '2027-12-01'], 4, '2028-02-01');
    expect([s.band, s.year_start, s.ended_on]).toEqual([3, '2028-01-14', null]);
    expect(last(s)).toBe('4 new clients — rate kept');
  });

  it('a short year is one step down, and another short year another', () => {
    const s = simulate(3, REACHED, ['2027-02-01', '2027-05-01', '2027-08-01', '2028-03-01', '2028-09-01'], 4, '2029-01-20');
    expect([s.band, s.year_start]).toEqual([1, '2029-01-14']);
    expect(s.events.map((e) => e.text)).toEqual(['reached the top rate', '3 new clients — down one step', '2 new clients — down one step']);
  });

  it('reaching the target again during the year is one step up straight away', () => {
    const dates = ['2027-02-01', '2027-05-01', '2027-08-01', '2028-02-01', '2028-03-01', '2028-04-01', '2028-06-10'];
    const s = simulate(3, REACHED, dates, 4, '2028-07-01');
    expect([s.band, s.year_start]).toEqual([3, '2028-06-10']);
    expect(last(s)).toBe('4 new clients — up one step');
  });

  it('no new client is the lowest step, and another such year ends the agreement', () => {
    let s = simulate(3, REACHED, [], 4, '2028-02-01');
    expect([s.band, s.ended_on]).toEqual([0, null]);
    s = simulate(3, REACHED, [], 4, '2029-02-01');
    expect(s.ended_on).toBe('2029-01-14');
  });

  it('at the lowest step a short year keeps the lowest step', () => {
    const s = simulate(3, REACHED, ['2028-03-01'], 4, '2029-02-01');
    expect([s.band, s.ended_on]).toEqual([0, null]);
    expect(last(s)).toBe('1 new client — stays at the lowest step');
  });

  it('an own ladder of two steps follows the same rule', () => {
    expect(simulate(1, REACHED, ['2027-02-01', '2027-05-01', '2027-08-01'], 4, '2028-02-01').band).toBe(0);
  });

  it('adds months like PHP (+12 months from 29 Feb runs into 1 Mar)', () => {
    expect([addMonths('2027-01-14', 12), addMonths('2028-02-29', 12), addMonths('2029-01-14', -3)]).toEqual(['2028-01-14', '2029-03-01', '2028-10-14']);
  });
});
