import { describe, it, expect } from 'vitest';
import { escapeCsvCell } from './useCsvExport';

describe('useCsvExport escapeCsvCell', () => {
  it('prefixes formula-starting strings to prevent CSV injection', () => {
    expect(escapeCsvCell('=1+1')).toBe("'=1+1");
    expect(escapeCsvCell('@SUM(A1:A2)')).toBe("'@SUM(A1:A2)");
    expect(escapeCsvCell('+84901234567')).toBe('+84901234567');
    expect(escapeCsvCell('+84 (90) 123-4567')).toBe('+84 (90) 123-4567');
    expect(escapeCsvCell('+CMD|calc')).toBe("'+CMD|calc");
    expect(escapeCsvCell('-5000+CMD')).toBe("'-5000+CMD");
    expect(escapeCsvCell('\tcmd')).toBe("'\tcmd");
  });

  it('keeps plain positive and negative numbers unchanged', () => {
    expect(escapeCsvCell(-5000)).toBe('-5000');
    expect(escapeCsvCell('-5000')).toBe('-5000');
    expect(escapeCsvCell('1234.50')).toBe('1234.50');
  });

  it('quotes cells containing commas, quotes, newlines, or carriage returns', () => {
    expect(escapeCsvCell('a,b')).toBe('"a,b"');
    expect(escapeCsvCell('a"b')).toBe('"a""b"');
    expect(escapeCsvCell('a\rb')).toBe('"a\rb"');
    expect(escapeCsvCell('=HYPERLINK("http://x","y")')).toBe('"\'=HYPERLINK(""http://x"",""y"")"');
  });
});
