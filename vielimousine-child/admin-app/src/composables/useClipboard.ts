import { onBeforeUnmount, ref } from 'vue';

function legacyCopy(text: string): boolean {
  // Trang mở qua http không có navigator.clipboard.
  const active = document.activeElement as HTMLElement | null;
  const area = document.createElement('textarea');
  area.value = text;
  area.setAttribute('readonly', '');
  area.style.cssText = 'position:fixed;top:0;opacity:0';
  // Đặt trong dialog đang mở, nếu không bẫy focus sẽ giành lại vùng chọn.
  (active?.closest('[role="dialog"]') ?? document.body).appendChild(area);
  area.select();
  try {
    return document.execCommand('copy');
  } catch {
    return false;
  } finally {
    area.remove();
    active?.focus();
  }
}

/** Sao chép và giữ cờ `copied` trong 2 giây để đổi biểu tượng nút. */
export function useClipboard() {
  const copied = ref(false);
  let timer: ReturnType<typeof setTimeout> | undefined;

  async function copy(text: string): Promise<boolean> {
    let ok: boolean;
    try {
      await navigator.clipboard.writeText(text);
      ok = true;
    } catch {
      ok = legacyCopy(text);
    }
    clearTimeout(timer);
    copied.value = ok;
    if (ok) timer = setTimeout(() => { copied.value = false; }, 2000);
    return ok;
  }

  onBeforeUnmount(() => clearTimeout(timer));
  return { copied, copy };
}
