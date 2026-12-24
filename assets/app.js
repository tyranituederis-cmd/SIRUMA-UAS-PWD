/**
 * AULA AKADEMIA — Vanilla ES6+ UI & AJAX Controller
 * 100% Offline-Ready, Zero External Libs, Zero alert()/confirm()/prompt()
 */

(() => {
  'use strict';

  const body = document.body;
  const csrfToken = body ? (body.dataset.csrf || '') : '';
  const serverNowAttr = body ? (body.dataset.serverNow || '') : '';
  const serverOffsetMs = serverNowAttr ? (Date.parse(serverNowAttr) - Date.now()) : 0;

  function serverNowMs() {
    return Date.now() + (Number.isFinite(serverOffsetMs) ? serverOffsetMs : 0);
  }

  function qs(sel, root = document) {
    return root.querySelector(sel);
  }

  function qsa(sel, root = document) {
    return Array.from(root.querySelectorAll(sel));
  }

  function buatEl(tag, attrs = {}, teks = null) {
    const el = document.createElement(tag);
    Object.entries(attrs).forEach(([k, v]) => {
      if (v === null || v === undefined) return;
      if (k === 'class') {
        el.className = v;
      } else {
        el.setAttribute(k, String(v));
      }
    });
    if (teks !== null) {
      el.textContent = String(teks);
    }
    return el;
  }

  // -------------------------------------------------------------------
  // 1. TOAST NOTIFICATION SYSTEM
  // -------------------------------------------------------------------
  function tampilkanToast(pesan, tipe = 'info', durasi = 4800) {
    const root = qs('#toastRoot');
    if (!root || !pesan) return;
    const item = buatEl('div', { class: `toast ${tipe}`, role: 'status' });
    const icon = buatEl('span', { 'aria-hidden': 'true' }, tipe === 'success' ? '✦' : (tipe === 'error' ? '!' : '◇'));
    icon.style.fontWeight = '700';
    icon.style.color = 'var(--gold)';
    const isi = buatEl('div', {}, pesan);
    item.appendChild(icon);
    item.appendChild(isi);
    root.appendChild(item);

    setTimeout(() => {
      item.style.opacity = '0';
      item.style.transform = 'translateY(8px)';
      item.style.transition = 'opacity 0.25s ease, transform 0.25s ease';
      setTimeout(() => item.remove(), 260);
    }, durasi);
  }

  // Baca flash message dari server
  qsa('[data-flash-msg]').forEach((el) => {
    const msg = el.getAttribute('data-flash-msg');
    const tipe = el.getAttribute('data-flash-type') || 'info';
    if (msg) {
      tampilkanToast(msg, tipe, 5400);
    }
  });

  // -------------------------------------------------------------------
  // 2. MODAL HELPERS & CUSTOM CONFIRM/REASON DIALOG
  // -------------------------------------------------------------------
  function bukaModal(id) {
    const modal = document.getElementById(id);
    if (!modal) return;
    modal.classList.add('open');
  }

  function tutupModal(id) {
    const modal = document.getElementById(id);
    if (!modal) return;
    modal.classList.remove('open');
  }

  qsa('[data-close-modal]').forEach((btn) => {
    btn.addEventListener('click', () => tutupModal(btn.getAttribute('data-close-modal')));
  });

  qsa('.modal-backdrop').forEach((backdrop) => {
    backdrop.addEventListener('click', (ev) => {
      if (ev.target === backdrop) {
        backdrop.classList.remove('open');
      }
    });
  });

  let pendingConfirmResolve = null;

  function bukaKonfirmasi(opsi = {}) {
    const modal = qs('#confirmModal');
    const titleEl = qs('#confirmModalTitle');
    const msgEl = qs('#confirmModalMessage');
    const reasonWrap = qs('#confirmReasonWrap');
    const reasonLabel = qs('#confirmReasonLabel');
    const reasonInput = qs('#confirmReasonInput');
    const okBtn = qs('#confirmOkBtn');
    if (!modal || !okBtn) {
      return Promise.resolve({ confirmed: false, reason: '' });
    }

    titleEl.textContent = opsi.judul || 'Konfirmasi Tindakan';
    msgEl.textContent = opsi.pesan || 'Apakah Anda yakin ingin melanjutkan?';
    okBtn.textContent = opsi.tombolOk || 'Lanjutkan';
    okBtn.className = opsi.kelasOk ? `btn btn-sm ${opsi.kelasOk}` : 'btn btn-primary btn-sm';

    if (opsi.mintaAlasan) {
      reasonWrap.classList.remove('hidden');
      reasonLabel.textContent = opsi.labelAlasan || 'Alasan / Catatan';
      reasonInput.value = '';
      reasonInput.placeholder = opsi.placeholderAlasan || 'Tuliskan alasan singkat...';
    } else {
      reasonWrap.classList.add('hidden');
      reasonInput.value = '';
    }

    modal.classList.add('open');
    if (opsi.mintaAlasan) {
      setTimeout(() => reasonInput.focus(), 60);
    }

    return new Promise((resolve) => {
      pendingConfirmResolve = resolve;
    });
  }

  function selesaiKonfirmasi(confirmed) {
    const modal = qs('#confirmModal');
    const reasonInput = qs('#confirmReasonInput');
    const alasan = reasonInput ? reasonInput.value.trim() : '';
    if (modal) modal.classList.remove('open');
    if (pendingConfirmResolve) {
      const fn = pendingConfirmResolve;
      pendingConfirmResolve = null;
      fn({ confirmed, reason: alasan });
    }
  }

  const btnOk = qs('#confirmOkBtn');
  const btnCancel = qs('#confirmCancelBtn');
  const btnCloseConfirm = qs('#confirmCloseBtn');
  if (btnOk) btnOk.addEventListener('click', () => selesaiKonfirmasi(true));
  if (btnCancel) btnCancel.addEventListener('click', () => selesaiKonfirmasi(false));
  if (btnCloseConfirm) btnCloseConfirm.addEventListener('click', () => selesaiKonfirmasi(false));

  // Wire otomatis seluruh form dengan data-confirm="..."
  document.addEventListener('submit', async (ev) => {
    const form = ev.target;
    if (!(form instanceof HTMLFormElement)) return;
    const msg = form.getAttribute('data-confirm');
    if (!msg || form.dataset.confirmed === '1') return;

    ev.preventDefault();
    const mintaAlasan = form.hasAttribute('data-confirm-reason');
    const wajibAlasan = form.getAttribute('data-confirm-required') === '1';
    const hasil = await bukaKonfirmasi({
      judul: form.getAttribute('data-confirm-title') || 'Konfirmasi Tindakan',
      pesan: msg,
      tombolOk: form.getAttribute('data-confirm-ok') || 'Ya, Lanjutkan',
      kelasOk: form.getAttribute('data-confirm-class') || 'btn-primary',
      mintaAlasan,
      labelAlasan: form.getAttribute('data-confirm-reason-label') || 'Alasan / Catatan',
      placeholderAlasan: form.getAttribute('data-confirm-reason') || 'Tuliskan alasan...',
    });

    if (!hasil.confirmed) return;
    if (wajibAlasan && hasil.reason.length < 3) {
      tampilkanToast('Mohon tuliskan alasan minimal 3 karakter.', 'warning');
      return;
    }

    if (mintaAlasan) {
      const targetName = form.getAttribute('data-reason-field') || 'catatan';
      let hidden = form.querySelector(`input[name="${targetName}"]`);
      if (!hidden) {
        hidden = buatEl('input', { type: 'hidden', name: targetName });
        form.appendChild(hidden);
      }
      hidden.value = hasil.reason;
    }

    form.dataset.confirmed = '1';
    form.submit();
  });

  // -------------------------------------------------------------------
  // 3. NAVIGASI MOBILE & DROPDOWN NOTIFIKASI
  // -------------------------------------------------------------------
  const navToggle = qs('#btnNavToggle');
  const navMenu = qs('#navMenu');
  if (navToggle && navMenu) {
    navToggle.addEventListener('click', () => {
      navMenu.classList.toggle('open');
    });
  }

  const notifBtn = qs('#btnNotifToggle');
  const notifDrop = qs('#notifDropdown');
  if (notifBtn && notifDrop) {
    notifBtn.addEventListener('click', (ev) => {
      ev.stopPropagation();
      const open = notifDrop.classList.toggle('open');
      notifBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.addEventListener('click', (ev) => {
      if (!notifDrop.contains(ev.target) && ev.target !== notifBtn) {
        notifDrop.classList.remove('open');
        notifBtn.setAttribute('aria-expanded', 'false');
      }
    });
  }

  const markAllBtn = qs('#btnMarkAllRead');
  if (markAllBtn) {
    markAllBtn.addEventListener('click', async () => {
      try {
        const fd = new FormData();
        fd.append('aksi', 'baca_notif');
        fd.append('csrf_token', csrfToken);
        const resp = await fetch('cek_bentrok.php', {
          method: 'POST',
          headers: { 'X-CSRF-Token': csrfToken },
          body: fd,
        });
        const data = await resp.json();
        if (data.ok) {
          qsa('.notif-item.unread').forEach((el) => el.classList.remove('unread'));
          const badge = qs('#notifBadge');
          if (badge) {
            badge.textContent = '0';
            badge.classList.add('hidden');
          }
          tampilkanToast('Semua notifikasi telah ditandai dibaca.', 'success');
        }
      } catch (err) {
        tampilkanToast('Gagal memperbarui status notifikasi.', 'error');
      }
    });
  }

  // -------------------------------------------------------------------
  // 4. MODAL PENCARIAN CEPAT NAVBAR
  // -------------------------------------------------------------------
  const openSearchBtn = qs('#btnOpenSearch');
  const searchInput = qs('#quickSearchInput');
  const searchResults = qs('#quickSearchResults');
  let searchTimer = null;

  function bukaSearch() {
    bukaModal('searchModal');
    if (searchInput) {
      setTimeout(() => searchInput.focus(), 60);
    }
  }

  if (openSearchBtn) {
    openSearchBtn.addEventListener('click', bukaSearch);
  }

  document.addEventListener('keydown', (ev) => {
    if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 'k') {
      ev.preventDefault();
      bukaSearch();
    } else if (ev.key === 'Escape') {
      qsa('.modal-backdrop.open').forEach((m) => m.classList.remove('open'));
      if (notifDrop) notifDrop.classList.remove('open');
      if (pendingConfirmResolve) selesaiKonfirmasi(false);
    }
  });

  if (searchInput && searchResults) {
    searchInput.addEventListener('input', () => {
      clearTimeout(searchTimer);
      const q = searchInput.value.trim();
      if (q.length < 2) {
        searchResults.textContent = '';
        searchResults.appendChild(buatEl('p', { class: 'muted italic', style: 'font-size:13px;padding:10px 4px;' }, 'Ketik minimal 2 karakter untuk menelusuri data kampus.'));
        return;
      }
      searchTimer = setTimeout(async () => {
        try {
          const resp = await fetch(`cek_bentrok.php?aksi=cari&q=${encodeURIComponent(q)}`);
          const data = await resp.json();
          searchResults.textContent = '';
          if (!data.ok || !Array.isArray(data.hasil) || data.hasil.length === 0) {
            searchResults.appendChild(buatEl('p', { class: 'muted italic', style: 'font-size:13px;padding:10px 4px;' }, 'Tidak ditemukan hasil yang cocok.'));
            return;
          }
          data.hasil.forEach((item) => {
            const link = buatEl('a', { href: item.url || 'jadwal.php', class: 'search-item' });
            const kiri = buatEl('div');
            kiri.appendChild(buatEl('strong', { style: 'display:block;font-size:13.5px;' }, item.judul));
            kiri.appendChild(buatEl('span', { class: 'muted', style: 'font-size:12px;' }, item.subjudul));
            const tag = buatEl('span', { class: 'chip' }, item.kategori);
            link.appendChild(kiri);
            link.appendChild(tag);
            searchResults.appendChild(link);
          });
        } catch (err) {
          searchResults.textContent = '';
          searchResults.appendChild(buatEl('p', { class: 'muted', style: 'font-size:13px;padding:10px 4px;' }, 'Gagal memuat pencarian.'));
        }
      }, 220);
    });
  }

  // -------------------------------------------------------------------
  // 5. LIVE COUNTDOWN TTL (TERKALIBRASI JAM SERVER DATABASE)
  // -------------------------------------------------------------------
  function updateCountdowns() {
    const chips = qsa('[data-expires-at]');
    if (chips.length === 0) return;
    const now = serverNowMs();

    chips.forEach((chip) => {
      const expStr = chip.getAttribute('data-expires-at');
      const target = Date.parse(expStr);
      const label = chip.querySelector('[data-ttl-text]') || chip;
      if (!Number.isFinite(target)) return;

      const diffSec = Math.floor((target - now) / 1000);
      if (diffSec <= 0) {
        label.textContent = 'Kedaluwarsa';
        chip.classList.add('urgent');
        return;
      }
      const jam = Math.floor(diffSec / 3600);
      const mnt = Math.floor((diffSec % 3600) / 60);
      const dtk = diffSec % 60;
      const pad = (n) => String(n).padStart(2, '0');
      label.textContent = `${pad(jam)}j ${pad(mnt)}m ${pad(dtk)}d`;
      if (diffSec < 1800) {
        chip.classList.add('urgent');
      } else {
        chip.classList.remove('urgent');
      }
    });
  }

  updateCountdowns();
  setInterval(updateCountdowns, 1000);

  // -------------------------------------------------------------------
  // 6. TABS UMUM (Login / Tiket / Admin / Ajukan)
  // -------------------------------------------------------------------
  qsa('[data-tab-target]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const group = btn.getAttribute('data-tab-group') || 'default';
      const target = btn.getAttribute('data-tab-target');
      qsa(`[data-tab-group="${group}"][data-tab-target]`).forEach((b) => b.classList.remove('active'));
      btn.classList.add('active');
      qsa(`[data-tab-panel="${group}"]`).forEach((panel) => {
        if (panel.id === target) {
          panel.classList.remove('hidden');
        } else {
          panel.classList.add('hidden');
        }
      });
    });
  });

  // -------------------------------------------------------------------
  // 7. QUICK-FILL AKUN DEMO (Hanya DEV_MODE di login.php)
  // -------------------------------------------------------------------
  qsa('[data-demo-email]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const emailEl = qs('#loginEmail');
      const passEl = qs('#loginPassword');
      if (emailEl && passEl) {
        emailEl.value = btn.getAttribute('data-demo-email') || '';
        passEl.value = 'password';
        tampilkanToast(`Akun demo ${emailEl.value} diisikan.`, 'info', 2500);
        emailEl.focus();
      }
    });
  });

  // -------------------------------------------------------------------
  // 8. FORM AJUKAN.PHP (DINAMIS + LIVE DRY-RUN AJAX)
  // -------------------------------------------------------------------
  const formAjukan = qs('#formAjukan');
  if (formAjukan) {
    const tipeInput = qs('#tipeAksiInput');
    const modeBtns = qsa('[data-mode-btn]');
    const sections = qsa('[data-mode-section]');
    const splitCheck = qs('#splitClassToggle');
    const splitBox = qs('#splitRoom2Box');
    const cakupanSelect = qs('#cakupanSelect');
    const cakupanHint = qs('#cakupanHint');
    const moveJadwalSelect = qs('#moveJadwalRef');
    const swapASelect = qs('#swapJadwalA');
    const swapBSelect = qs('#swapJadwalB');
    const swapInfo = qs('#swapPreviewBox');
    const btnDryRun = qs('#btnDryRun');
    const dryRunBox = qs('#dryRunResult');

    function setMode(mode) {
      if (tipeInput) tipeInput.value = mode;
      modeBtns.forEach((b) => {
        const aktif = b.getAttribute('data-mode-btn') === mode;
        b.classList.toggle('active', aktif);
      });
      sections.forEach((sec) => {
        const list = (sec.getAttribute('data-mode-section') || '').split(/\s+/);
        const show = list.includes(mode);
        sec.classList.toggle('hidden', !show);
        // Matikan required pada field tersembunyi agar validasi browser tidak macet
        qsa('input, select, textarea', sec).forEach((inp) => {
          inp.disabled = !show;
        });
      });
      // Re-evaluasi split room 2
      if (mode === 'ADD' && splitCheck && splitBox) {
        const aktifSplit = splitCheck.checked;
        splitBox.classList.toggle('hidden', !aktifSplit);
        qsa('select, input', splitBox).forEach((inp) => {
          inp.disabled = !aktifSplit;
        });
      }
      if (dryRunBox) dryRunBox.textContent = '';
    }

    modeBtns.forEach((b) => {
      b.addEventListener('click', () => setMode(b.getAttribute('data-mode-btn')));
    });

    if (splitCheck && splitBox) {
      splitCheck.addEventListener('change', () => {
        const mode = tipeInput ? tipeInput.value : 'BOOK';
        const on = mode === 'ADD' && splitCheck.checked;
        splitBox.classList.toggle('hidden', !on);
        qsa('select, input', splitBox).forEach((inp) => {
          inp.disabled = !on;
        });
      });
    }

    if (cakupanSelect && cakupanHint) {
      const updateHint = () => {
        if (cakupanSelect.value === 'EFFECTIVE_FROM') {
          cakupanHint.textContent = 'Sistem akan mengekspansi setiap tanggal di hari yang sama hingga masa berlaku jadwal berakhir dan otomatis melewati LIBUR/UTS/UAS.';
        } else {
          cakupanHint.textContent = 'Hanya memindahkan pertemuan pada satu tanggal yang dipilih.';
        }
      };
      cakupanSelect.addEventListener('change', updateHint);
      updateHint();
    }

    if (moveJadwalSelect) {
      moveJadwalSelect.addEventListener('change', () => {
        const opt = moveJadwalSelect.options[moveJadwalSelect.selectedIndex];
        if (!opt || !opt.value) return;
        const jm = qs('#moveJamMulai');
        const js = qs('#moveJamSelesai');
        const pes = qs('#jumlahPesertaInput');
        if (jm && opt.dataset.mulai) jm.value = opt.dataset.mulai;
        if (js && opt.dataset.selesai) js.value = opt.dataset.selesai;
        if (pes && opt.dataset.peserta) pes.value = opt.dataset.peserta;
      });
    }

    function updateSwapPreview() {
      if (!swapASelect || !swapBSelect || !swapInfo) return;
      const optA = swapASelect.options[swapASelect.selectedIndex];
      const optB = swapBSelect.options[swapBSelect.selectedIndex];
      swapInfo.textContent = '';
      if (!optA || !optA.value || !optB || !optB.value) {
        swapInfo.appendChild(buatEl('p', { class: 'muted italic', style: 'margin:0;' }, 'Pilih Jadwal A dan Jadwal B untuk melihat pratinjau pertukaran ruang & pihak kedua.'));
        return;
      }
      if (optA.value === optB.value) {
        swapInfo.appendChild(buatEl('p', { style: 'margin:0;color:var(--st-rejected-fg);font-weight:600;' }, 'Jadwal A dan Jadwal B harus berbeda.'));
        return;
      }
      const p1 = buatEl('p', { style: 'margin:0 0 6px;' });
      p1.appendChild(buatEl('strong', {}, 'A → '));
      p1.appendChild(document.createTextNode(`${optA.dataset.label} akan menempati ruang ${optB.dataset.ruang}`));
      const p2 = buatEl('p', { style: 'margin:0 0 6px;' });
      p2.appendChild(buatEl('strong', {}, 'B → '));
      p2.appendChild(document.createTextNode(`${optB.dataset.label} akan menempati ruang ${optA.dataset.ruang}`));
      const p3 = buatEl('p', { class: 'muted', style: 'margin:0;font-size:12.5px;' }, `Pihak kedua (penerima konfirmasi): ${optB.dataset.dosen || '-'}. Batas soft lock: 12 jam.`);
      swapInfo.appendChild(p1);
      swapInfo.appendChild(p2);
      swapInfo.appendChild(p3);
    }

    if (swapASelect) swapASelect.addEventListener('change', updateSwapPreview);
    if (swapBSelect) swapBSelect.addEventListener('change', updateSwapPreview);

    // Init mode dari hidden input
    setMode(tipeInput ? tipeInput.value : 'BOOK');
    updateSwapPreview();

    // Live Dry-Run AJAX
    if (btnDryRun && dryRunBox) {
      btnDryRun.addEventListener('click', async () => {
        btnDryRun.disabled = true;
        btnDryRun.textContent = 'Memeriksa...';
        dryRunBox.textContent = '';
        try {
          const fd = new FormData(formAjukan);
          fd.set('aksi', 'dry_run');
          fd.set('csrf_token', csrfToken);
          const resp = await fetch('cek_bentrok.php', {
            method: 'POST',
            headers: { 'X-CSRF-Token': csrfToken },
            body: fd,
          });
          const data = await resp.json();
          if (!data.ok && (!data.konflik || data.konflik.length === 0)) {
            const box = buatEl('div', { class: 'callout callout-err' });
            box.appendChild(buatEl('div', {}, data.pesan || 'Gagal memeriksa ketersediaan.'));
            dryRunBox.appendChild(box);
          } else if (data.konflik && data.konflik.length === 0) {
            const box = buatEl('div', { class: 'callout callout-ok' });
            const isi = buatEl('div');
            isi.appendChild(buatEl('strong', { style: 'display:block;margin-bottom:3px;' }, 'Slot Tersedia — Bebas Bentrok 4 Dimensi'));
            let ket = data.pesan || 'Tidak ditemukan bentrok ruangan, dosen, rombel, kapasitas, maupun fasilitas.';
            if (Array.isArray(data.tanggal_aktif) && data.tanggal_aktif.length > 1) {
              ket += ` Total tanggal aktif: ${data.tanggal_aktif.length} pertemuan.`;
            }
            if (Array.isArray(data.dilewati) && data.dilewati.length > 0) {
              ket += ` Melewati ${data.dilewati.length} tanggal libur/ujian.`;
            }
            isi.appendChild(document.createTextNode(ket));
            box.appendChild(isi);
            dryRunBox.appendChild(box);
          } else {
            const cls = data.bisa_preempt ? 'callout callout-warn' : 'callout callout-err';
            const box = buatEl('div', { class: cls, style: 'flex-direction:column;gap:8px;' });
            const head = buatEl('strong', {}, data.bisa_preempt
              ? `Terdeteksi ${data.konflik.length} bentrok prioritas lebih rendah (dapat masuk antrean untuk Force Preempt oleh Admin)`
              : `Terdeteksi ${data.konflik.length} bentrok yang harus diperbaiki:`);
            box.appendChild(head);
            const list = buatEl('ul', { style: 'margin:0;padding-left:18px;font-size:13px;' });
            data.konflik.forEach((kf) => {
              const li = buatEl('li', { style: 'margin-bottom:4px;' });
              li.appendChild(buatEl('strong', {}, `[${kf.dimensi} · ${kf.kode}] `));
              li.appendChild(document.createTextNode(`${kf.tanggal ? kf.tanggal + ' — ' : ''}${kf.pesan}`));
              if (kf.preemptable && kf.conflict_kode_tiket) {
                li.appendChild(buatEl('span', { class: 'badge badge-preempted', style: 'margin-left:6px;' }, `Preemptable: ${kf.conflict_kode_tiket} (P${kf.conflict_prioritas})`));
              }
              list.appendChild(li);
            });
            box.appendChild(list);
            dryRunBox.appendChild(box);
          }
        } catch (err) {
          const box = buatEl('div', { class: 'callout callout-err' });
          box.appendChild(buatEl('div', {}, 'Koneksi ke server cek bentrok gagal. Pastikan XAMPP Apache & MySQL aktif.'));
          dryRunBox.appendChild(box);
        } finally {
          btnDryRun.disabled = false;
          btnDryRun.textContent = 'Cek Ketersediaan';
        }
      });
    }
  }

  // -------------------------------------------------------------------
  // 9. MODAL FORCE PREEMPT (ADMIN.PHP)
  // -------------------------------------------------------------------
  qsa('[data-open-preempt]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const id = btn.getAttribute('data-preempt-id');
      const kode = btn.getAttribute('data-preempt-kode');
      let victims = [];
      try {
        victims = JSON.parse(btn.getAttribute('data-preempt-victims') || '[]');
      } catch (e) {
        victims = [];
      }
      const idInput = qs('#preemptMainId');
      const kodeLabel = qs('#preemptMainKode');
      const listWrap = qs('#preemptVictimsList');
      if (idInput) idInput.value = id || '';
      if (kodeLabel) kodeLabel.textContent = kode || '';
      if (listWrap) {
        listWrap.textContent = '';
        victims.forEach((v) => {
          const row = buatEl('label', { class: 'chip-check', style: 'display:flex;width:100%;border-radius:10px;padding:10px 12px;' });
          const cb = buatEl('input', { type: 'checkbox', name: 'victim_ids[]', value: v.id, checked: 'checked' });
          const txt = buatEl('span', {}, `${v.kode_tiket} · P${v.prioritas} — ${v.pesan}`);
          row.appendChild(cb);
          row.appendChild(txt);
          listWrap.appendChild(row);
        });
      }
      bukaModal('preemptModal');
    });
  });

  // Expose helper global
  window.AulaUI = {
    toast: tampilkanToast,
    konfirmasi: bukaKonfirmasi,
    bukaModal,
    tutupModal,
  };
})();
