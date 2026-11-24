export function escapeCsvCell(cell: unknown): string {
  if (cell === null || cell === undefined) return '';
  let s = String(cell);
  // Prevent CSV formula injection (Excel/Sheets) while keeping plain negative numbers intact.
  // Plain numbers and international phone numbers (+84 901-234-567) contain no formula syntax; leave them intact.
  const isPlainNumber = /^-?\d+(\.\d+)?$/.test(s);
  const isPhone = /^\+\d[\d\s().-]*$/.test(s);
  if (!isPlainNumber && !isPhone && /^[=+\-@\t\r]/.test(s)) {
    s = `'${s}`;
  }
  if (s.includes(',') || s.includes('"') || s.includes('\n') || s.includes('\r')) {
    return `"${s.replace(/"/g, '""')}"`;
  }
  return s;
}

export function useCsvExport() {
  function downloadCsv(filename: string, headers: string[], rows: unknown[][]): void {
    const BOM = '\uFEFF';
    const csv =
      BOM +
      headers.map(escapeCsvCell).join(',') +
      '\n' +
      rows.map((r) => r.map(escapeCsvCell).join(',')).join('\n');

    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    URL.revokeObjectURL(url);
  }

  return { downloadCsv };
}
