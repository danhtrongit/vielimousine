function r(n){if(n==null)return"";let e=String(n);const o=/^-?\d+(\.\d+)?$/.test(e),s=/^\+\d[\d\s().-]*$/.test(e);return!o&&!s&&/^[=+\-@\t\r]/.test(e)&&(e=`'${e}`),e.includes(",")||e.includes('"')||e.includes(`
`)||e.includes("\r")?`"${e.replace(/"/g,'""')}"`:e}function a(){function n(e,o,s){const d="\uFEFF"+o.map(r).join(",")+`
`+s.map(u=>u.map(r).join(",")).join(`
`),i=new Blob([d],{type:"text/csv;charset=utf-8;"}),c=URL.createObjectURL(i),t=document.createElement("a");t.href=c,t.download=e,document.body.appendChild(t),t.click(),document.body.removeChild(t),URL.revokeObjectURL(c)}return{downloadCsv:n}}export{a as u};
