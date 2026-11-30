(() => {
  const CFG = window.ASLY_CFG || {};
  const BASE = CFG.baseUrl || "";
  const IS_ADMIN = !!CFG.isAdmin;
  const EN = !!CFG.isEn;
  const tr = (ar, en) => EN ? en : ar;
  const apiUrl = path => `${BASE}/${path.replace(/^\/+/, "")}`;
  const fmtMoney = n => `${Number(n || 0).toLocaleString("en-US", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
  })} ${EN ? "EGP" : "ج.م"}`;
  const esc = str => {
    const d = document.createElement("div");
    d.textContent = str == null ? "" : String(str);
    return d.innerHTML;
  };
  const normalizeWa = phone => {
    let d = String(phone || "").replace(/\D+/g, "");
    if (!d) return "";
    if (d.startsWith("00")) d = d.slice(2);
    if (d.startsWith("01") && d.length === 11) return "2" + d;
    return d;
  };
  const INLINE_FALLBACK_SVG = "data:image/svg+xml;charset=UTF-8," + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="240" height="180" viewBox="0 0 240 180"><defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#effafa"/><stop offset="100%" stop-color="#fffbf0"/></linearGradient></defs><rect width="240" height="180" rx="18" fill="url(#g)"/><rect x="8" y="8" width="224" height="164" rx="14" fill="none" stroke="#14b4b8" stroke-opacity="0.22" stroke-width="1.5"/><text x="120" y="92" text-anchor="middle" font-family="Arial,sans-serif" font-weight="900" font-size="26" fill="#0d9499">ASLY</text><text x="120" y="116" text-anchor="middle" font-family="Arial,sans-serif" font-weight="700" font-size="11" fill="#c58b24" letter-spacing="2">TECH STORE</text></svg>');
  const fallbackImg = () => CFG.store?.logoCardUrl || INLINE_FALLBACK_SVG;
  window.aslyImgErr = el => {
    if (!el) return;
    el.onerror = null;
    el.src = INLINE_FALLBACK_SVG;
  };
  function showToast(msg, isError = false) {
    const wrap = document.getElementById("toastContainer");
    if (!wrap) return;
    const t = document.createElement("div");
    t.className = "toast" + (isError ? " error" : "");
    t.textContent = msg;
    wrap.appendChild(t);
    setTimeout(() => t.remove(), 4200);
  }
  async function apiFetch(path, options = {}) {
    const headers = Object.assign({
      "X-CSRF-Token": CFG.csrfToken
    }, options.headers || {});
    if (options.json) {
      headers["Content-Type"] = "application/json";
      options.body = JSON.stringify(options.json);
      delete options.json;
    }
    const res = await fetch(apiUrl(path), Object.assign({}, options, {
      headers: headers
    }));
    const data = await res.json();
    if (!data.ok) {
      throw new Error(data.error || tr("حدث خطأ أثناء تنفيذ العملية", "An error occurred"));
    }
    return data;
  }
  function playScanBeep() {
    try {
      const ctx = new (window.AudioContext || window.webkitAudioContext);
      const now = ctx.currentTime;
      const osc = ctx.createOscillator();
      const gain = ctx.createGain();
      osc.type = "sine";
      osc.frequency.setValueAtTime(880, now);
      osc.frequency.setValueAtTime(1174, now + .07);
      gain.gain.setValueAtTime(.1, now);
      gain.gain.exponentialRampToValueAtTime(.01, now + .18);
      osc.connect(gain);
      gain.connect(ctx.destination);
      osc.start(now);
      osc.stop(now + .18);
    } catch (_) {}
  }
  function playScanErrorTone() {
    try {
      const ctx = new (window.AudioContext || window.webkitAudioContext);
      const now = ctx.currentTime;
      const osc = ctx.createOscillator();
      const gain = ctx.createGain();
      osc.type = "triangle";
      osc.frequency.setValueAtTime(240, now);
      osc.frequency.setValueAtTime(180, now + .11);
      gain.gain.setValueAtTime(.12, now);
      gain.gain.exponentialRampToValueAtTime(.01, now + .24);
      osc.connect(gain);
      gain.connect(ctx.destination);
      osc.start(now);
      osc.stop(now + .24);
    } catch (_) {}
  }
  const AR_KEYMAP_MULTI = [ [ "لا", "b" ], [ "لآ", "B" ], [ "لأ", "G" ], [ "لإ", "T" ] ];
  const AR_KEYMAP_SINGLE = {
    "ض": "q", "ص": "w", "ث": "e", "ق": "r", "ف": "t", "غ": "y", "ع": "u", "ه": "i", "خ": "o", "ح": "p",
    "ج": "[", "د": "]", "ش": "a", "س": "s", "ي": "d", "ب": "f", "ل": "g", "ا": "h", "أ": "H", "ت": "j",
    "ن": "k", "م": "l", "ك": ";", "ط": "'", "ئ": "z", "ء": "x", "ؤ": "c", "ر": "v", "ى": "n", "ة": "m",
    "و": ",", "ز": ".", "ظ": "/", "ذ": "`",
    "٠": "0", "١": "1", "٢": "2", "٣": "3", "٤": "4", "٥": "5", "٦": "6", "٧": "7", "٨": "8", "٩": "9"
  };
  function convertArabicWedgeToAscii(str) {
    let s = String(str || "");
    for (const [ from, to ] of AR_KEYMAP_MULTI) {
      s = s.split(from).join(to);
    }
    let out = "";
    for (const ch of s) {
      out += AR_KEYMAP_SINGLE[ch] !== undefined ? AR_KEYMAP_SINGLE[ch] : ch;
    }
    return out;
  }
  function normalizeScannedCode(raw, forceConvertArabic = false) {
    let val = String(raw || "").replace(/[\u0000-\u001F\u007F]+/g, "").trim();
    if (!val) return "";
    if (forceConvertArabic || (!val.includes(" ") && /[\u0600-\u06FF]/.test(val) && /[-0-9/:?=]/.test(val))) {
      val = convertArabicWedgeToAscii(val);
    }
    if (/code=/i.test(val)) {
      const m = val.match(/[?&]code=([^&#\s]+)/i);
      if (m && m[1]) {
        try {
          return decodeURIComponent(m[1]).trim();
        } catch (_) {
          return m[1].trim();
        }
      }
    }
    return val;
  }
  function getActiveTabName() {
    const activePanel = document.querySelector(".tab-panel.active");
    return activePanel ? activePanel.id.replace(/^tab-/, "") : (IS_ADMIN ? "overview" : "quick-scanner");
  }
  function pulseScannerPill() {
    const pill = document.getElementById("globalScannerPill");
    if (!pill) return;
    pill.classList.remove("pulse");
    void pill.offsetWidth;
    pill.classList.add("pulse");
    setTimeout(() => pill.classList.remove("pulse"), 900);
  }
  let hudTimer = null;
  function showGlobalScanHud(html, variant = "hud-success", durationMs = 6000) {
    const hud = document.getElementById("globalScanHud");
    if (!hud) return;
    if (hudTimer) clearTimeout(hudTimer);
    hud.className = `global-scan-hud visible ${variant}`;
    hud.innerHTML = html;
    hud.querySelector("[data-close-hud]")?.addEventListener("click", () => {
      hud.classList.remove("visible");
    });
    if (durationMs > 0) {
      hudTimer = setTimeout(() => hud.classList.remove("visible"), durationMs);
    }
  }
  function renderQrInto(el, text, cellSize = 4) {
    if (!el) return;
    el.innerHTML = "";
    if (!text) return;
    if (typeof window.qrcode !== "function") {
      if (typeof window.AslyLazy === "function") {
        window.AslyLazy(apiUrl("assets/vendor/qrcode.js")).then(() => {
          renderQrInto(el, text, cellSize);
        }).catch(() => {});
      }
      return;
    }
    try {
      const qr = window.qrcode(0, "M");
      qr.addData(String(text));
      qr.make();
      el.innerHTML = qr.createSvgTag({
        cellSize: cellSize,
        margin: 2,
        scalable: false
      });
    } catch (_) {
      el.textContent = text;
    }
  }
  function renderBarcodeInto(svgEl, code) {
    if (!svgEl) return;
    svgEl.innerHTML = "";
    if (!code) return;
    if (typeof window.JsBarcode !== "function") {
      if (typeof window.AslyLazy === "function") {
        window.AslyLazy(apiUrl("assets/vendor/JsBarcode.all.min.js")).then(() => {
          renderBarcodeInto(svgEl, code);
        }).catch(() => {});
      }
      return;
    }
    try {
      window.JsBarcode(svgEl, String(code), {
        format: "CODE128",
        lineColor: "#0b1b22",
        width: 1.1,
        height: 26,
        displayValue: false,
        margin: 1
      });
    } catch (_) {}
  }
  function printHtmlSnippet(title, bodyHtml) {
    const win = window.open("", "_blank", "width=780,height=700");
    if (!win) {
      showToast(tr("يرجى السماح بالنوافذ المنبثقة للطباعة", "Please allow pop-ups to print"), true);
      return;
    }
    win.document.write(`<!DOCTYPE html><html dir="${EN ? "ltr" : "rtl"}" lang="${EN ? "en" : "ar"}"><head><meta charset="UTF-8"><title>${esc(title)}</title>\n      <style>\n        body { font-family: Tahoma, Arial, sans-serif; direction: ${EN ? "ltr" : "rtl"}; margin: 16px; color: #1e293b; background: #ffffff; }\n        @media print { body { margin: 4mm; } }\n      </style>\n    </head><body>${bodyHtml}<script>window.onload=function(){setTimeout(function(){window.print();},250);};<\/script></body></html>`);
    win.document.close();
  }
  window.openModal = id => document.getElementById(id)?.classList.add("open");
  window.closeModal = id => document.getElementById(id)?.classList.remove("open");
  const staffAllowedTabs = new Set([ "quick-scanner", "pos", "maintenance", "screens" ]);
  const tabTitles = {
    overview: tr("لوحة المبيعات اليومية والأرباح الصافية", "Daily Sales & Net Profit Overview"),
    "quick-scanner": tr("كاشف السعر السريع", "Quick Price Scanner"),
    pos: tr("نقطة البيع وإصدار الفواتير الرسمية", "Point of Sale & Official Invoicing"),
    "add-product": tr("إضافة منتج جديد (مسح الكود أو توليد QR تلقائي)", "Add Product (Scan Barcode or Generate Auto QR)"),
    inventory: tr("إدارة المخزون والأجهزة واستيكرات الأكواد", "Inventory Catalog & Printable Stickers"),
    screens: tr("البحث عن الاسكرينات ومكانها على الرف", "Screen Protectors Search & Shelf Location"),
    maintenance: tr("إدارة الصيانة التفاعلية بالـ QR والمراحل والإيميل", "Interactive QR Maintenance, Stages & Email"),
    staff: tr("إدارة الموظفين وصلاحيات النظام", "Staff Accounts & Role Permissions"),
    settings: tr("الهوية البصرية وقنوات التواصل وإعدادات البريد", "Brand Identity, Contact Channels & SMTP")
  };
  document.addEventListener("DOMContentLoaded", () => {
    if (document.getElementById("tab-screens")) bootScreens();
    if (document.getElementById("prodKindRow")) initAddKind();
  });

  window.switchTab = async tabName => {
    if (!IS_ADMIN && !staffAllowedTabs.has(tabName)) {
      tabName = "quick-scanner";
    }
    await stopAllCameras();
    document.querySelectorAll(".side-btn").forEach(b => {
      b.classList.toggle("active", b.dataset.tab === tabName);
    });
    document.querySelectorAll(".tab-panel").forEach(p => {
      p.classList.toggle("active", p.id === `tab-${tabName}`);
    });
    const titleEl = document.getElementById("activePageTitle");
    if (titleEl && tabTitles[tabName]) titleEl.textContent = tabTitles[tabName];
    document.getElementById("appSidebar")?.classList.remove("open");
    if (tabName === "overview" && IS_ADMIN) loadOverviewReport();
    if (tabName === "pos") loadPosCatalog();
    if (tabName === "inventory" && IS_ADMIN) loadInventoryTable();
    if (tabName === "screens") bootScreens();
    if (tabName === "maintenance") loadMaintenanceList();
    if (tabName === "staff" && IS_ADMIN) loadUsersList();
    if (tabName === "settings" && IS_ADMIN) loadSettingsData();
    if (tabName === "quick-scanner") showQuickStage("scan");
    document.getElementById("sidebarOverlay")?.classList.remove("visible");
    document.getElementById("appSidebar")?.classList.remove("open");
    if (tabName === "add-product") {
      if (window.AslyAddFlow) {
        window.AslyAddFlow.clear();
        window.AslyAddFlow.stage("scan");
      }
    }
  };
  document.querySelectorAll(".side-btn[data-tab]").forEach(btn => {
    btn.addEventListener("click", () => window.switchTab(btn.dataset.tab));
  });
  function setSidebarOpen(open) {
    const sb = document.getElementById("appSidebar");
    const ov = document.getElementById("sidebarOverlay");
    if (sb) sb.classList.toggle("open", open);
    if (ov) ov.classList.toggle("visible", open);
  }
  [
    ["btnMobileSidebar", "toggle"],
    ["sidebarEdgeBtn", "toggle"],
    ["sidebarOverlay", "close"]
  ].forEach(([id, mode]) => {
    document.getElementById(id)?.addEventListener("click", () => {
      const isOpen = document.getElementById("appSidebar")?.classList.contains("open");
      setSidebarOpen(mode === "close" ? false : !isOpen);
    });
  });
  function camToast(mountId, message, variant, holdMs) {
    if (window.AslyTurboScanner && typeof window.AslyTurboScanner.toast === "function") {
      return window.AslyTurboScanner.toast(mountId, message, variant, holdMs);
    }
    return false;
  }
  async function startCameraScanner(mountId, onScanSuccess, extraOpts = {}) {
    await stopCameraScanner(mountId);
    if (window.AslyTurboScanner) {
      return await window.AslyTurboScanner.start(mountId, decodedText => {
        if (mountId !== "posCameraReader") playScanBeep();
        onScanSuccess(decodedText.trim());
      }, Object.assign({ isEn: EN }, extraOpts));
    }
    return false;
  }
  async function stopCameraScanner(mountId) {
    if (window.AslyTurboScanner) {
      await window.AslyTurboScanner.stop(mountId);
    }
  }
  function resetScanButtons() {
    const pairs = [
      ["btnStartQuickCam", "btnStopQuickCam"],
      ["btnStartQuickCam", "btnStopQuickCam"]
    ];
    pairs.forEach(([startId, stopId]) => {
      const bStart = document.getElementById(startId);
      const bStop = document.getElementById(stopId);
      if (bStart) bStart.style.display = "inline-flex";
      if (bStop) bStop.style.display = "none";
    });
  }
  async function stopAllCameras() {
    if (window.AslyTurboScanner) {
      await window.AslyTurboScanner.stopAll();
    }
    const bStopQuick = document.getElementById("btnStopQuickCam");
    const bStartQuick = document.getElementById("btnStartQuickCam");
    if (bStopQuick) bStopQuick.style.display = "none";
    if (bStartQuick) bStartQuick.style.display = "inline-flex";
    const posCamWrap = document.getElementById("posCameraWrap");
    if (posCamWrap) posCamWrap.style.display = "none";
  }
  async function loadOverviewReport() {
    if (!IS_ADMIN) return;
    const dFrom = document.getElementById("repDateFrom")?.value || "";
    const dTo = document.getElementById("repDateTo")?.value || "";
    try {
      const data = await apiFetch(`api/pos.php?action=list&date_from=${encodeURIComponent(dFrom)}&date_to=${encodeURIComponent(dTo)}`);
      const s = data.summary;
      const kpiWrap = document.getElementById("overviewKpis");
      if (kpiWrap) {
        if (IS_ADMIN) {
          const cap = CFG.inventoryStats || {};
          kpiWrap.innerHTML = `\n            <div class="kpi-card hero-kpi">\n              <div class="kpi-label">${tr("إجمالي النقدية الداخلة (مبيعات + صيانة)", "Total Cash Inflow (Sales + Repairs)")}</div>\n              <div class="kpi-value">${fmtMoney(s.combined_revenue)}</div>\n              <div class="kpi-sub">${s.invoices_count} ${tr("فاتورة بيع", "invoices")} + ${s.maintenance_delivered_count} ${tr("صيانة مسلمة", "repairs")}</div>\n            </div>\n            <div class="kpi-card" style="border-color:var(--db-gold-500);background:var(--db-gold-50);">\n              <div class="kpi-label" style="color:var(--db-gold-600);">${tr("صافي الربح الحقيقي للفترة", "True Net Profit")}</div>\n              <div class="kpi-value" style="color:#059669;">${fmtMoney(s.combined_net_profit)}</div>\n              <div class="kpi-sub">${tr("المبيعات:", "Sales:")} ${fmtMoney(s.sales_profit)} | ${tr("الصيانة:", "Repairs:")} ${fmtMoney(s.maintenance_profit)}</div>\n            </div>\n            <div class="kpi-card">\n              <div class="kpi-label">${tr("إيراد فواتير المبيعات", "Sales Revenue")}</div>\n              <div class="kpi-value">${fmtMoney(s.sales_revenue)}</div>\n              <div class="kpi-sub">${tr("القطع المباعة:", "Units sold:")} ${s.items_sold_count}</div>\n            </div>\n            <div class="kpi-card">\n              <div class="kpi-label">${tr("إيراد الصيانة المسلمة", "Delivered Repair Revenue")}</div>\n              <div class="kpi-value">${fmtMoney(s.maintenance_revenue)}</div>\n              <div class="kpi-sub">${s.maintenance_delivered_count} ${tr("تذكرة ممسوحة البيانات", "wiped tickets")}</div>\n            </div>\n            <div class="kpi-card">\n              <div class="kpi-label">${tr("رأس مال البضاعة بالمخزن", "Current Stock Capital")}</div>\n              <div class="kpi-value">${fmtMoney(cap.total_capital || 0)}</div>\n              <div class="kpi-sub">${cap.total_units || 0} ${tr("قطعة", "units")} (${cap.total_skus || 0} SKU)</div>\n            </div>\n          `;
        } else {
          kpiWrap.innerHTML = `\n            <div class="kpi-card hero-kpi">\n              <div class="kpi-label">${tr("إجمالي الفواتير الصادرة بالفترة", "Total Issued Invoices")}</div>\n              <div class="kpi-value">${fmtMoney(s.sales_revenue)}</div>\n              <div class="kpi-sub">${s.invoices_count} ${tr("فاتورة", "invoices")} • ${s.items_sold_count} ${tr("قطعة مباعة", "items")}</div>\n            </div>\n            <div class="kpi-card">\n              <div class="kpi-label">${tr("كاشف السعر السريع", "Quick Price Scanner")}</div>\n              <div class="kpi-value" style="font-size:1.15rem;">${tr("فحص بالكاميرا", "Camera Lookup")}</div>\n              <div class="kpi-sub"><button class="btn btn-gold btn-sm" onclick="switchTab('quick-scanner')">${tr("فتح الاسكانر الآن", "Open Scanner")}</button></div>\n            </div>\n            <div class="kpi-card">\n              <div class="kpi-label">${tr("نقطة البيع والفواتير", "POS & Invoicing")}</div>\n              <div class="kpi-value" style="font-size:1.15rem;">${tr("بيع وإصدار فاتورة", "Issue Sale Invoice")}</div>\n              <div class="kpi-sub"><button class="btn btn-teal btn-sm" onclick="switchTab('pos')">${tr("فتح نقطة البيع", "Open POS")}</button></div>\n            </div>\n          `;
        }
      }
      const invBody = document.getElementById("dailyInvoicesBody");
      if (invBody) {
        if (!data.invoices.length) {
          invBody.innerHTML = `<tr><td colspan="${IS_ADMIN ? 9 : 7}" style="text-align:center;padding:26px;color:var(--db-muted);">${tr("لا توجد فواتير مبيعات مسجلة في هذه الفترة.", "No sales invoices recorded in this period.")}</td></tr>`;
        } else {
          invBody.innerHTML = data.invoices.map(inv => {
            const itemsSummary = (inv.items || []).map(i => `${esc(i.product_name)} (×${i.quantity})`).join(" + ");
            return `\n              <tr>\n                <td style="direction:ltr;font-weight:800;">${esc(inv.invoice_number)}</td>\n                <td style="direction:ltr;font-size:0.8rem;">${esc(inv.created_at)}</td>\n                <td>\n                  <strong>${esc(inv.customer_name)}</strong>\n                  ${inv.customer_phone ? `<div style="font-size:0.76rem;color:var(--db-muted);direction:ltr;">${esc(inv.customer_phone)}</div>` : ""}\n                </td>\n                <td style="max-width:260px;font-size:0.84rem;">${itemsSummary}</td>\n                <td>${esc(inv.sold_by_name)}</td>\n                <td style="font-weight:900;color:var(--db-teal-800);">${fmtMoney(inv.total_amount)}</td>\n                ${IS_ADMIN ? `\n                  <td style="color:var(--db-muted);">${fmtMoney(inv.total_cost)}</td>\n                  <td style="font-weight:800;color:#059669;">+${fmtMoney(inv.total_profit)}</td>\n                ` : ""}\n                <td>\n                  <button type="button" class="btn btn-teal btn-sm" onclick="openSavedInvoice(${inv.id})">${tr("عرض / صورة / واتساب", "View / PNG / WhatsApp")}</button>\n                </td>\n              </tr>\n            `;
          }).join("");
        }
      }
      if (IS_ADMIN) {
        const mRevBody = document.getElementById("dailyMaintRevBody");
        if (mRevBody) {
          if (!data.maintenance_revenues.length) {
            mRevBody.innerHTML = `<tr><td colspan="8" style="text-align:center;padding:20px;color:var(--db-muted);">${tr("لا توجد أجهزة صيانة مسلمة في هذه الفترة.", "No delivered repair tickets in this period.")}</td></tr>`;
          } else {
            mRevBody.innerHTML = data.maintenance_revenues.map(mr => `\n              <tr>\n                <td style="direction:ltr;font-weight:800;">${esc(mr.ticket_code_ref)}</td>\n                <td style="direction:ltr;">${esc(mr.revenue_date)}</td>\n                <td>${esc(mr.device_category)}</td>\n                <td style="font-weight:900;color:var(--db-teal-800);">${fmtMoney(mr.amount_paid)}</td>\n                <td>${fmtMoney(mr.parts_cost)}</td>\n                <td style="font-weight:800;color:#059669;">+${fmtMoney(mr.net_profit)}</td>\n                <td>${esc(mr.payment_method)}</td>\n                <td>${esc(mr.delivered_by_name || "—")}</td>\n              </tr>\n            `).join("");
          }
        }
      }
    } catch (err) {
      showToast(err.message, true);
    }
  }
  document.getElementById("btnLoadReport")?.addEventListener("click", loadOverviewReport);
  document.querySelectorAll(".js-date-preset").forEach(btn => {
    btn.addEventListener("click", () => {
      const now = new Date;
      const iso = d => d.toISOString().slice(0, 10);
      let from = iso(now);
      let to = iso(now);
      if (btn.dataset.preset === "yesterday") {
        const y = new Date(now);
        y.setDate(y.getDate() - 1);
        from = to = iso(y);
      } else if (btn.dataset.preset === "month") {
        from = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, "0")}-01`;
      }
      document.getElementById("repDateFrom").value = from;
      document.getElementById("repDateTo").value = to;
      loadOverviewReport();
    });
  });
  let lastQuickProduct = null;
  async function lookupQuickPrice(code) {
    if (!code) return { ok: false, message: "" };
    const resWrap = document.getElementById("quickScanResult");
    try {
      const data = await apiFetch(`api/scanner.php?action=lookup&code=${encodeURIComponent(code)}`);
      if (data.is_maintenance_ticket && data.ticket) {
        resWrap.innerHTML = `\n          <div class="price-reveal-card">\n            <span class="role-pill role-admin" style="margin-bottom:10px;"><i class="fa-solid fa-screwdriver-wrench"></i> ${tr("تذكرة صيانة ممسوحة", "Scanned Repair Ticket")}</span>\n            <h3 style="margin:6px 0;">${esc(data.ticket.device_model)} (${esc(data.ticket.ticket_code)})</h3>\n            <p>${tr("العميل:", "Customer:")} <strong>${esc(data.ticket.customer_name)}</strong></p>\n            <button type="button" class="btn btn-teal" onclick="switchTab('maintenance'); setTimeout(()=>openMaintTicket(${data.ticket.id}), 250);">${tr("فتح ملف الصيانة الآن", "Open Ticket Now")}</button>\n          </div>\n        `;
        return { ok: true, kind: "ticket", label: data.ticket.ticket_code };
      }
      if (!data.found) {
        resWrap.innerHTML = `\n          <div class="card" style="border-color:#fca5a5;text-align:center;padding:34px;">\n            <h3 style="color:#b91c1c;margin:0 0 8px;">${tr("لم يتم العثور على منتج بالكود:", "No product found for code:")} <span style="direction:ltr;">${esc(data.scanned_code)}</span></h3>\n            <p style="color:var(--db-muted);margin:0 0 16px;">${tr("هذا الكود غير مسجل بالمخزن حتى الآن.", "This code is not registered in inventory yet.")}</p>\n            ${IS_ADMIN ? `<button type="button" class="btn btn-teal" onclick="prefillNewProductCode('${esc(data.scanned_code)}')"><i class="fa-solid fa-plus"></i> ${tr("تسجيل كمنتج جديد بهذا الكود", "Register New Product with Code")}</button>` : ""}\n          </div>\n        `;
        showQuickStage("result");
        return { ok: false, message: tr("الكود غير مسجل بالمخزن", "Code is not registered in inventory") };
      }
      const p = data.product;
      lastQuickProduct = p;
      const prodTitle = p.display_name || p.name;
      const prodSpecs = p.display_specs || p.specs || "";
      const decoyBtnHtml = `<i class="fa-solid fa-eye"></i> ${tr("اعرض سعر الشراء", "Show Purchase Price")}`;
      const hideBtnHtml = `<i class="fa-solid fa-eye-slash"></i> ${tr("إخفاء السعر", "Hide Price")}`;
      resWrap.innerHTML = `
        <div class="quick-price-card">
          <div class="quick-price-name">${esc(prodTitle)}</div>
          <div class="quick-price-specs">${esc(prodSpecs)}</div>
          <div class="quick-price-val">${fmtMoney(p.sell_price)}</div>
          <div class="quick-price-meta">
            <span>${tr("المتاح:", "In Stock:")} <strong>${p.quantity}</strong></span>
            <span>${esc(p.category_label)}</span>
            <span>${esc(p.condition_label)}</span>
          </div>
          <div class="quick-price-tools">
            <button type="button" class="btn btn-ghost btn-sm" id="btnShowDecoyCost">${decoyBtnHtml}</button>
            ${p.quantity > 0 ? `<button type="button" class="btn btn-teal btn-sm" id="btnQuickSellNow"><i class="fa-solid fa-cart-plus"></i> ${tr("بيع وإصدار فاتورة", "Sell & Invoice")}</button>` : ""}
          </div>
          <div class="decoy-cost-box" id="decoyCostBox">
            <div style="font-size:0.76rem;color:var(--db-gold-600);font-weight:700;">${tr("أقل سعر بيع مسموح", "Minimum Floor Price")}</div>
            <div style="font-size:1.3rem;font-weight:900;color:var(--db-teal-800);">${fmtMoney(p.display_floor_price)}</div>
          </div>
          <div class="quick-price-code"><span>${tr("الكود", "Code")}</span> <strong style="direction:ltr;display:inline-block;">${esc(p.barcode || data.scanned_code || "")}</strong></div>
          <div class="quick-price-phone"><i class="fa-solid fa-phone"></i> <span style="direction:ltr;display:inline-block;">01154639718</span></div>
        </div>
      `;
      document.getElementById("btnShowDecoyCost")?.addEventListener("click", ev => {
        const box = document.getElementById("decoyCostBox");
        if (!box) return;
        const open = box.classList.toggle("visible");
        ev.currentTarget.innerHTML = open ? hideBtnHtml : decoyBtnHtml;
      });
      document.getElementById("btnQuickSellNow")?.addEventListener("click", () => {
        if (lastQuickProduct) {
          window.switchTab("pos");
          setTimeout(() => addToPosCart(lastQuickProduct, { viaScan: true }), 100);
        }
      });
      return { ok: true, kind: "product", label: prodTitle };
    } catch (err) {
      showToast(err.message, true);
      return { ok: false, message: err.message };
    }
  }
  window.prefillNewProductCode = code => {
    window.switchTab("add-product");
    const inp = document.getElementById("prodBarcode");
    if (inp) {
      inp.value = code;
      syncSlimCodeStrip();
      updateLiveStickerPreview();
    }
    const idEl = document.getElementById("prodId");
    if (idEl) idEl.value = "0";
    if (window.AslyAddFlow) window.AslyAddFlow.stage("form", "price");
  };
  function showQuickStage(name) {
    const scanStage = document.getElementById("quickStageScan");
    const resStage = document.getElementById("quickStageResult");
    if (scanStage) scanStage.style.display = name === "scan" ? "block" : "none";
    if (resStage) resStage.style.display = name === "result" ? "block" : "none";
    if (name === "scan") {
      const inp = document.getElementById("quickCodeInput");
      if (inp) inp.value = "";
    }
  }
  document.getElementById("btnQuickScanNext")?.addEventListener("click", () => {
    showQuickStage("scan");
    window.setTimeout(() => {
      document.getElementById("btnStartQuickCam")?.click();
    }, 240);
  });
  async function runQuickScan(code) {
    const clean = (code || "").trim();
    if (!clean) return;
    camToast("quickCameraReader", tr("جاري قراءة الكود...", "Reading code..."), "info", 1400);
    document.getElementById("quickCodeInput").value = clean;
    const outcome = await lookupQuickPrice(clean);
    if (outcome && outcome.ok) {
      stopCameraScanner("quickCameraReader");
      resetScanButtons();
      showQuickStage("result");
    } else {
      camToast(
        "quickCameraReader",
        outcome && outcome.message
          ? outcome.message
          : tr("الكود غير مسجل — جرّب تاني", "Code not registered — try again"),
        "err",
        3600
      );
    }
  }
  document.getElementById("btnStartQuickCam")?.addEventListener("click", async () => {
    const ok = await startCameraScanner("quickCameraReader", code => { runQuickScan(code); }, {
      onClose: () => resetScanButtons()
    });
    if (ok) {
      document.getElementById("btnStartQuickCam").style.display = "none";
      document.getElementById("btnStopQuickCam").style.display = "inline-flex";
    }
  });
  document.getElementById("btnStopQuickCam")?.addEventListener("click", () => stopAllCameras());
  document.getElementById("quickScanFile")?.addEventListener("change", async e => {
    const file = e.target.files?.[0];
    if (!file || !window.AslyTurboScanner) return;
    try {
      const decoded = await window.AslyTurboScanner.scanFile(file);
      playScanBeep();
      document.getElementById("quickCodeInput").value = decoded;
      lookupQuickPrice(decoded);
    } catch (_) {
      playScanErrorTone();
      showToast(tr("لم يتم التعرف على باركود واضح في الصورة", "Could not detect a clear barcode in the selected image"), true);
    }
    e.target.value = "";
  });
  document.getElementById("quickManualForm")?.addEventListener("submit", e => {
    e.preventDefault();
    lookupQuickPrice(document.getElementById("quickCodeInput").value.trim());
  });
  let posProductsCache = [];
  let posCart = [];
  let activeInvoiceData = null;
  let lastAddedPosProductId = null;
  let posSearchDebounce = null;
  function scrollToPosInvoice() {
    const invCard = document.getElementById("posInvoiceCard");
    if (invCard && window.innerWidth > 860) {
      invCard.scrollIntoView({ behavior: "smooth", block: "start" });
    }
  }
  window.scrollToPosInvoice = scrollToPosInvoice;
  function resetPosScanFeedbackIdle() {
    const box = document.getElementById("posScanFeedbackBox");
    const camLog = document.getElementById("posCameraLiveLog");
    const hud = document.getElementById("globalScanHud");
    if (box) {
      box.className = "pos-scan-feedback";
      box.innerHTML = `<div class="pos-scan-idle-row">
        <span class="pos-scan-icon-orb"><i class="fa-solid fa-qrcode"></i></span>
        <div style="flex:1;min-width:180px;">
          <strong>${tr("جاهز للإضافة الفورية بالباركود أو الـ QR", "Instant Barcode & QR Addition Ready")}</strong>
          <div style="font-size:0.79rem;color:var(--db-muted);">${tr("امسح الكود بمسدس الباركود في أي مكان بالصفحة أو بالكاميرا أو اضغط على المنتج — سيظهر تأكيد الإضافة والكمية والإجمالي هنا فوراً.", "Scan anywhere with your barcode gun, use camera scan, or click any product below — confirmation appears right here.")}</div>
        </div>
      </div>`;
    }
    if (camLog) {
      camLog.className = "pos-cam-live-log";
      camLog.innerHTML = `<i class="fa-solid fa-crosshairs" style="color:var(--db-teal-700);"></i>
        <span>${tr("وجّه الكاميرا نحو الباركود أو الـ QR — ستُضاف القطع فوراً للفاتورة مع تنبيه صوتي وعداد مباشر", "Point camera at barcode/QR — items add immediately with sound & live counter")}</span>`;
    }
    if (hud) {
      hud.classList.remove("visible");
    }
  }
  function renderPosScanFeedbackSuccess(product, itemInCart) {
    const box = document.getElementById("posScanFeedbackBox");
    const camLog = document.getElementById("posCameraLiveLog");
    const totalItems = posCart.reduce((a, i) => a + i.quantity, 0);
    const grandTotal = posCart.reduce((a, i) => a + i.unit_sold_price * i.quantity, 0);
    const pName = product.display_name || product.name || itemInCart.name;
    const rawImg = product.image_path || itemInCart.image_path || "";
    const img = rawImg ? apiUrl(rawImg) : fallbackImg();
    const bCode = product.barcode || itemInCart.barcode || "";
    if (box) {
      box.className = "pos-scan-feedback is-added";
      void box.offsetWidth;
      box.innerHTML = `<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
        <div style="display:flex;align-items:center;gap:12px;min-width:210px;flex:1;">
          <img src="${esc(img)}" onerror="aslyImgErr(this)" alt="" style="width:52px;height:52px;object-fit:cover;border-radius:12px;border:2px solid #10b981;background:#fff;flex-shrink:0;">
          <div>
            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:2px;">
              <span style="background:#10b981;color:#fff;font-size:0.74rem;font-weight:900;padding:2px 10px;border-radius:999px;"><i class="fa-solid fa-circle-check"></i> ${tr("مضاف حالياً بالفاتورة", "In Active Invoice")}</span>
              <span style="background:var(--db-teal-50);color:var(--db-teal-800);font-size:0.76rem;font-weight:900;padding:2px 9px;border-radius:999px;">${tr("الكمية بالفاتورة:", "In Cart:")} ×${itemInCart.quantity}</span>
            </div>
            <strong style="font-size:0.96rem;color:var(--db-text);display:block;">${esc(pName)}</strong>
            <span style="font-size:0.78rem;color:var(--db-muted);">${tr("سعر الوحدة:", "Unit:")} <strong style="color:var(--db-teal-800);">${fmtMoney(itemInCart.unit_sold_price)}</strong>${bCode ? ` • <span style="direction:ltr;display:inline-block;">${esc(bCode)}</span>` : ""}</span>
          </div>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <div class="scan-qty-bar" style="margin-top:0;padding:6px 10px;">
            <label for="posScanQty">${tr("الكمية", "Qty")}</label>
            <input type="number" min="1" max="${Number(itemInCart.max_qty) || 99}" step="1" value="1" id="posScanQty" class="scan-qty-input" data-pid="${Number(itemInCart.product_id)}">
            <span class="scan-qty-hint">${tr("Enter تضيف وتكمل المسح", "Enter adds & keeps scanning")}</span>
          </div>
          <div style="text-align:end;margin-inline-end:4px;">
            <div style="font-size:0.74rem;color:var(--db-muted);font-weight:700;">${tr("إجمالي الفاتورة الآن", "Invoice Total")} (${totalItems})</div>
            <strong style="font-size:1.12rem;color:#047857;">${fmtMoney(grandTotal)}</strong>
          </div>
          <button type="button" class="btn btn-teal btn-sm" onclick="scrollToPosInvoice()"><i class="fa-solid fa-file-invoice-dollar"></i> ${tr("عرض الفاتورة", "View Invoice")}</button>
          <button type="button" class="btn btn-danger btn-sm" onclick="removePosItemByPid(${Number(itemInCart.product_id)})"><i class="fa-solid fa-trash-can"></i> ${tr("حذف", "Remove")}</button>
        </div>
      </div>`;
    }
    const qtyField = document.getElementById("posScanQty");
    if (qtyField) {
      qtyField.addEventListener("keydown", async ev => {
        if (ev.key !== "Enter") return;
        ev.preventDefault();
        const want = Math.max(1, parseInt(qtyField.value, 10) || 1);
        const pid = Number(qtyField.getAttribute("data-pid"));
        const prod = posProductsCache.find(x => Number(x.id) === pid) || product;
        const added = addToPosCart(prod, { qty: want, viaScan: true });
        if (added) {
          camToast("posCameraReader", tr("تمت الإضافة — جاهز للمسح التالي", "Added — ready for next scan"), "ok", 2200);
          const nextQty = document.getElementById("posScanQty");
          if (nextQty) {
            nextQty.value = "1";
            nextQty.focus();
            nextQty.select();
          }
        }
      });
      window.setTimeout(() => {
        qtyField.focus();
        qtyField.select();
      }, 120);
    }
    if (camLog) {
      camLog.className = "pos-cam-live-log added";
      camLog.innerHTML = `<i class="fa-solid fa-circle-check"></i> <span>${tr("بالفاتورة الآن:", "In Invoice:")} <strong>${esc(pName)}</strong> (×${itemInCart.quantity}) — ${tr("الإجمالي:", "Total:")} <strong>${fmtMoney(grandTotal)}</strong> (${totalItems} ${tr("قطع", "items")})</span>`;
    }
  }
  function syncPosFeedbackWithCart() {
    if (!posCart.length) {
      lastAddedPosProductId = null;
      resetPosScanFeedbackIdle();
      return;
    }
    let activeItem = posCart.find(i => Number(i.product_id) === Number(lastAddedPosProductId));
    if (!activeItem) {
      activeItem = posCart[posCart.length - 1];
      lastAddedPosProductId = Number(activeItem.product_id);
      document.getElementById("globalScanHud")?.classList.remove("visible");
    }
    const cachedProd = posProductsCache.find(p => Number(p.id) === Number(activeItem.product_id)) || activeItem;
    renderPosScanFeedbackSuccess(cachedProd, activeItem);
  }
  window.removePosItemByPid = pid => {
    const idx = posCart.findIndex(i => Number(i.product_id) === Number(pid));
    if (idx === -1) return;
    posCart.splice(idx, 1);
    renderPosCart(false);
    renderPosGrid();
    syncPosFeedbackWithCart();
  };
  function renderPosScanFeedbackError(titleMsg, subMsg, unknownCode = "") {
    const box = document.getElementById("posScanFeedbackBox");
    const camLog = document.getElementById("posCameraLiveLog");
    if (box) {
      box.className = "pos-scan-feedback is-error";
      box.innerHTML = `<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
        <div style="display:flex;align-items:center;gap:10px;">
          <span class="pos-scan-icon-orb" style="background:#fee2e2;color:#dc2626;"><i class="fa-solid fa-triangle-exclamation"></i></span>
          <div>
            <strong style="color:#b91c1c;display:block;font-size:0.93rem;">${esc(titleMsg)}</strong>
            <div style="font-size:0.8rem;color:#7f1d1d;">${esc(subMsg)}</div>
          </div>
        </div>
        ${IS_ADMIN && unknownCode ? `<button type="button" class="btn btn-teal btn-sm" onclick="prefillNewProductCode('${esc(unknownCode)}')"><i class="fa-solid fa-plus"></i> ${tr("تسجيل كمنتج جديد", "Register Product")}</button>` : ""}
      </div>`;
    }
    if (camLog) {
      camLog.className = "pos-cam-live-log";
      camLog.innerHTML = `<i class="fa-solid fa-triangle-exclamation" style="color:#dc2626;"></i> <span style="color:#b91c1c;">${esc(titleMsg)}</span>`;
    }
  }
  async function loadPosCatalog() {
    try {
      const q = document.getElementById("posSearchInput")?.value.trim() || "";
      const cat = document.getElementById("posCatFilter")?.value || "all";
      const data = await apiFetch(`api/products.php?in_stock=1&category=${encodeURIComponent(cat)}&q=${encodeURIComponent(q)}`);
      posProductsCache = data.products || [];
      renderPosGrid();
    } catch (err) {
      showToast(err.message, true);
    }
  }
  function renderPosGrid() {
    const grid = document.getElementById("posProductsGrid");
    if (!grid) return;
    if (!posProductsCache.length) {
      grid.innerHTML = `<div style="grid-column:1/-1;text-align:center;padding:30px;color:var(--db-muted);">${tr("لا توجد منتجات متاحة بالمخزن مطابقة للبحث.", "No matching in-stock products found.")}</div>`;
      return;
    }
    grid.innerHTML = posProductsCache.map(p => {
      const img = p.image_path ? apiUrl(p.image_path) : fallbackImg();
      const pName = p.display_name || p.name;
      const inCartItem = posCart.find(i => Number(i.product_id) === Number(p.id));
      return `
        <div class="pos-prod-tile ${inCartItem ? "in-cart" : ""}" data-pid="${p.id}">
          ${inCartItem ? `<span class="pos-tile-cart-badge"><i class="fa-solid fa-check"></i> ${tr("بالفاتورة", "In Cart")} ×${inCartItem.quantity}</span>` : ""}
          <img src="${esc(img)}" onerror="aslyImgErr(this)" alt="">
          <strong style="font-size:0.86rem;color:var(--db-text);line-height:1.3;">${esc(pName)}</strong>
          <div style="display:flex;justify-content:space-between;font-size:0.76rem;color:var(--db-muted);">
            <span>${tr("متاح:", "Qty:")} ${p.quantity}</span>
            <span style="direction:ltr;">${esc(p.barcode)}</span>
          </div>
          <div style="margin-top:auto;padding-top:6px;border-top:1px dashed var(--db-border);display:flex;justify-content:space-between;align-items:center;">
            <strong style="color:var(--db-teal-800);font-size:0.9rem;">${fmtMoney(p.sell_price)}</strong>
            <span style="font-size:0.74rem;color:${inCartItem ? "#059669" : "var(--db-gold-600)"};font-weight:800;">+ ${inCartItem ? tr("زيادة قطعة", "Add More") : tr("أضف", "Add")}</span>
          </div>
        </div>
      `;
    }).join("");
    grid.querySelectorAll(".pos-prod-tile").forEach(tile => {
      tile.addEventListener("click", () => {
        const pid = Number(tile.dataset.pid);
        const prod = posProductsCache.find(x => Number(x.id) === pid);
        if (prod) addToPosCart(prod, { viaScan: false });
      });
    });
  }
  function addToPosCart(product, opts = {}) {
    const addQty = Math.max(1, parseInt(opts.qty, 10) || 1);
    const pName = product.display_name || product.name;
    const availQty = Number(product.quantity) || 0;
    if (availQty <= 0) {
      playScanErrorTone();
      const msg = tr(`نفدت الكمية من المخزن للمنتج "${pName}"`, `"${pName}" is currently out of stock`);
      renderPosScanFeedbackError(msg, tr("يرجى مراجعة رصيد المخزن قبل البيع.", "Check inventory stock before selling."));
      showToast(msg, true);
      if (opts.viaScan) {
        showGlobalScanHud(`<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;"><div style="display:flex;align-items:center;gap:10px;"><i class="fa-solid fa-circle-xmark" style="color:#dc2626;font-size:1.35rem;"></i><strong>${esc(msg)}</strong></div><button type="button" class="btn btn-ghost btn-sm" data-close-hud="1"><i class="fa-solid fa-xmark"></i></button></div>`, "hud-error");
      }
      return false;
    }
    let itemRef = posCart.find(i => Number(i.product_id) === Number(product.id));
    if (itemRef) {
      if (itemRef.quantity + addQty > availQty) {
        playScanErrorTone();
        const maxMsg = tr(`وصلت لأقصى كمية متاحة بالمخزن (${availQty}) من "${pName}"`, `Reached max available stock (${availQty}) for "${pName}"`);
        renderPosScanFeedbackError(maxMsg, tr("لا يمكن إضافة قطع أكثر من الرصيد الفعلي بالمخزن.", "Cannot exceed physical inventory stock."));
        showToast(maxMsg, true);
        if (opts.viaScan) {
          showGlobalScanHud(`<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;"><div style="display:flex;align-items:center;gap:10px;"><i class="fa-solid fa-triangle-exclamation" style="color:#dc2626;font-size:1.35rem;"></i><strong>${esc(maxMsg)}</strong></div><button type="button" class="btn btn-ghost btn-sm" data-close-hud="1"><i class="fa-solid fa-xmark"></i></button></div>`, "hud-error");
        }
        return false;
      }
      itemRef.quantity += addQty;
      itemRef.max_qty = availQty;
    } else {
      itemRef = {
        product_id: Number(product.id),
        name: pName,
        barcode: product.barcode,
        image_path: product.image_path || "",
        max_qty: availQty,
        quantity: addQty,
        sell_price: Number(product.sell_price),
        min_sell_price: Number(product.min_sell_price),
        unit_sold_price: Number(product.sell_price),
        serial_imei: "",
        warranty_text: product.warranty_default || tr("ضمان الفحص والتجربة - أصلي تك ستور", "Certified ASLY Testing Warranty")
      };
      posCart.push(itemRef);
    }
    lastAddedPosProductId = Number(product.id);
    playScanBeep();
    renderPosCart(true);
    renderPosGrid();
    renderPosScanFeedbackSuccess(product, itemRef);
    const totalItems = posCart.reduce((a, i) => a + i.quantity, 0);
    const grandTotal = posCart.reduce((a, i) => a + i.unit_sold_price * i.quantity, 0);
    if (opts.viaScan) {
      showGlobalScanHud(`<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
        <div style="display:flex;align-items:center;gap:10px;">
          <i class="fa-solid fa-circle-check" style="color:#059669;font-size:1.45rem;"></i>
          <div>
            <strong style="color:#065f46;font-size:0.95rem;">${tr("تمت إضافة المنتج للفاتورة:", "Added to Invoice:")} ${esc(pName)} (×${itemRef.quantity})</strong>
            <div style="font-size:0.8rem;color:var(--db-muted);">${tr("سعر الوحدة:", "Unit:")} <strong>${fmtMoney(itemRef.unit_sold_price)}</strong> • ${tr("إجمالي الفاتورة:", "Invoice Total:")} <strong style="color:var(--db-teal-800);">${fmtMoney(grandTotal)}</strong> (${totalItems})</div>
          </div>
        </div>
        <div style="display:flex;gap:6px;align-items:center;">
          <button type="button" class="btn btn-teal btn-sm" onclick="scrollToPosInvoice()"><i class="fa-solid fa-file-invoice-dollar"></i> ${tr("الفاتورة", "Invoice")}</button>
          <button type="button" class="btn btn-ghost btn-sm" data-close-hud="1"><i class="fa-solid fa-xmark"></i></button>
        </div>
      </div>`, "hud-success", 4800);
    } else {
      showToast(tr(`تمت إضافة "${pName}" للفاتورة (الكمية: ×${itemRef.quantity})`, `Added "${pName}" to invoice (Qty: ×${itemRef.quantity})`));
    }
    return true;
  }
  function renderPosCart(highlightLatest = false) {
    const wrap = document.getElementById("posCartItemsList");
    const badge = document.getElementById("posCartBadge");
    const headerCount = document.getElementById("posCartCountHeader");
    const totalEl = document.getElementById("posTotalDisplay");
    const floatBar = document.getElementById("posFloatingCartBar");
    const floatCount = document.getElementById("posFloatingCount");
    const floatTotal = document.getElementById("posFloatingTotal");
    const totalItems = posCart.reduce((acc, i) => acc + i.quantity, 0);
    if (badge) {
      badge.style.display = totalItems > 0 ? "inline-block" : "none";
      badge.textContent = String(totalItems);
    }
    if (headerCount) {
      headerCount.style.display = totalItems > 0 ? "inline-block" : "none";
      headerCount.textContent = `${totalItems} ${tr("قطع", "items")}`;
    }
    if (!wrap) return;
    if (!posCart.length) {
      wrap.innerHTML = `<div style="text-align:center;padding:28px 16px;background:var(--db-bg);border-radius:14px;border:1px dashed var(--db-border);color:var(--db-muted);font-size:0.88rem;">${tr("السلة فارغة — اضغط على أي منتج أو امسح الكود بمسدس الباركود في أي مكان لإضافته للفاتورة فوراً.", "Cart is empty — click any product or scan its barcode anywhere to add it to the invoice.")}</div>`;
      if (totalEl) totalEl.textContent = fmtMoney(0);
      if (floatBar) floatBar.style.display = "none";
      return;
    }
    let grandTotal = 0;
    wrap.innerHTML = posCart.map((item, idx) => {
      const belowMin = item.unit_sold_price + .001 < item.min_sell_price;
      const sub = item.unit_sold_price * item.quantity;
      grandTotal += sub;
      const isHighlighted = highlightLatest && Number(item.product_id) === Number(lastAddedPosProductId);
      return `
        <div class="pos-cart-item ${isHighlighted ? "just-added" : ""}" data-cart-pid="${item.product_id}">
          <div style="display:flex;justify-content:space-between;align-items:start;gap:8px;margin-bottom:8px;">
            <div>
              <strong style="color:var(--db-text);font-size:0.93rem;">${esc(item.name)} <span style="color:#059669;font-weight:900;">(×${item.quantity})</span></strong>
              <div style="font-size:0.75rem;color:var(--db-muted);">${tr("سعر العرض:", "List:")} ${fmtMoney(item.sell_price)} | <strong style="color:#059669;">${tr("أقل سعر مسموح:", "Min Floor:")} ${fmtMoney(item.min_sell_price)}</strong></div>
            </div>
            <button type="button" class="btn btn-danger btn-sm" data-rm="${idx}">${tr("حذف", "Remove")}</button>
          </div>

          <div style="display:grid;grid-template-columns:95px 1fr;gap:10px;margin-bottom:8px;">
            <div>
              <label style="font-size:0.75rem;font-weight:700;">${tr("الكمية", "Qty")} (${item.max_qty})</label>
              <input type="number" min="1" max="${item.max_qty}" value="${item.quantity}" data-qty="${idx}" class="form-control" style="padding:7px 10px;">
            </div>
            <div>
              <label style="font-size:0.75rem;font-weight:700;">${tr("السعر الفعلي للقطعة *", "Agreed Unit Price *")}</label>
              <input type="number" step="0.01" min="${item.min_sell_price}" value="${item.unit_sold_price}" data-price="${idx}" class="form-control ${belowMin ? "price-error" : ""}" style="padding:7px 10px;font-weight:800;">
            </div>
          </div>

          ${belowMin ? `<div style="color:#dc2626;font-size:0.78rem;font-weight:800;margin-bottom:6px;"><i class="fa-solid fa-ban"></i> ${tr("غير مسموح بالبيع بأقل من الحد الأدنى", "Cannot sell below minimum floor price")} (${fmtMoney(item.min_sell_price)})!</div>` : ""}

          <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
            <input type="text" placeholder="${tr("السيريال / IMEI (اختياري)", "Serial / IMEI (optional)")}" value="${esc(item.serial_imei)}" data-sn="${idx}" class="form-control" style="padding:6px 10px;font-size:0.8rem;">
            <input type="text" placeholder="${tr("الضمان بالفاتورة", "Warranty note")}" value="${esc(item.warranty_text)}" data-war="${idx}" class="form-control" style="padding:6px 10px;font-size:0.8rem;">
          </div>
        </div>
      `;
    }).join("");
    if (totalEl) totalEl.textContent = fmtMoney(grandTotal);
    if (floatBar) {
      floatBar.style.display = "flex";
      if (floatCount) floatCount.textContent = String(totalItems);
      if (floatTotal) floatTotal.textContent = fmtMoney(grandTotal);
    }
    wrap.querySelectorAll("[data-rm]").forEach(b => {
      b.addEventListener("click", () => {
        posCart.splice(Number(b.dataset.rm), 1);
        renderPosCart(false);
        renderPosGrid();
        syncPosFeedbackWithCart();
      });
    });
    wrap.querySelectorAll("[data-qty]").forEach(inp => {
      inp.addEventListener("change", () => {
        const it = posCart[Number(inp.dataset.qty)];
        let v = parseInt(inp.value, 10) || 1;
        if (v < 1) v = 1;
        if (v > it.max_qty) {
          v = it.max_qty;
          showToast(tr(`أقصى كمية متاحة هي ${it.max_qty}`, `Max available quantity is ${it.max_qty}`), true);
        }
        it.quantity = v;
        renderPosCart(false);
        renderPosGrid();
        syncPosFeedbackWithCart();
      });
    });
    wrap.querySelectorAll("[data-price]").forEach(inp => {
      inp.addEventListener("input", () => {
        const idx = Number(inp.dataset.price);
        const it = posCart[idx];
        it.unit_sold_price = parseFloat(inp.value) || 0;
        const below = it.unit_sold_price + .001 < it.min_sell_price;
        inp.classList.toggle("price-error", below);
        const totalSum = posCart.reduce((a, c) => a + c.unit_sold_price * c.quantity, 0);
        if (totalEl) totalEl.textContent = fmtMoney(totalSum);
        if (floatTotal) floatTotal.textContent = fmtMoney(totalSum);
        syncPosFeedbackWithCart();
      });
      inp.addEventListener("blur", () => {
        renderPosCart(false);
        syncPosFeedbackWithCart();
      });
    });
    wrap.querySelectorAll("[data-sn]").forEach(inp => {
      inp.addEventListener("input", () => {
        posCart[Number(inp.dataset.sn)].serial_imei = inp.value;
      });
    });
    wrap.querySelectorAll("[data-war]").forEach(inp => {
      inp.addEventListener("input", () => {
        posCart[Number(inp.dataset.war)].warranty_text = inp.value;
      });
    });
  }
  async function lookupAndAddPosCode(rawCode) {
    const cleanCode = normalizeScannedCode(rawCode);
    if (!cleanCode) return;
    pulseScannerPill();
    try {
      const res = await apiFetch(`api/scanner.php?action=lookup&code=${encodeURIComponent(cleanCode)}`);
      if (res.is_maintenance_ticket && res.ticket) {
        playScanBeep();
        showGlobalScanHud(`<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
          <div style="display:flex;align-items:center;gap:10px;">
            <i class="fa-solid fa-screwdriver-wrench" style="color:var(--db-teal-700);font-size:1.35rem;"></i>
            <div>
              <strong>${tr("تم مسح تذكرة صيانة:", "Scanned Repair Ticket:")} ${esc(res.ticket.ticket_code)}</strong>
              <div style="font-size:0.8rem;color:var(--db-muted);">${esc(res.ticket.device_model)} — ${esc(res.ticket.customer_name)}</div>
            </div>
          </div>
          <div style="display:flex;gap:6px;">
            <button type="button" class="btn btn-teal btn-sm" onclick="switchTab('maintenance'); setTimeout(()=>openMaintTicket(${res.ticket.id}), 220);"><i class="fa-solid fa-arrow-up-right-from-square"></i> ${tr("فتح التذكرة", "Open Ticket")}</button>
            <button type="button" class="btn btn-ghost btn-sm" data-close-hud="1"><i class="fa-solid fa-xmark"></i></button>
          </div>
        </div>`, "hud-success", 7500);
        return;
      }
      if (res.found && res.product) {
        addToPosCart(res.product, { viaScan: true });
      } else {
        playScanErrorTone();
        const codeTxt = res.scanned_code || cleanCode;
        const errTitle = tr(`الكود "${codeTxt}" غير مسجل بالمخزن`, `Code "${codeTxt}" is not registered in inventory`);
        renderPosScanFeedbackError(errTitle, tr("تأكد من تسجيل المنتج أولاً في قسم إضافة منتج جديد.", "Register this barcode first in Add Product."), codeTxt);
        showGlobalScanHud(`<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
          <div style="display:flex;align-items:center;gap:10px;">
            <i class="fa-solid fa-circle-exclamation" style="color:#dc2626;font-size:1.35rem;"></i>
            <strong>${esc(errTitle)}</strong>
          </div>
          <div style="display:flex;gap:6px;">
            ${IS_ADMIN ? `<button type="button" class="btn btn-teal btn-sm" onclick="prefillNewProductCode('${esc(codeTxt)}')"><i class="fa-solid fa-plus"></i> ${tr("تسجيل المنتج", "Register")}</button>` : ""}
            <button type="button" class="btn btn-ghost btn-sm" data-close-hud="1"><i class="fa-solid fa-xmark"></i></button>
          </div>
        </div>`, "hud-error", 6500);
      }
    } catch (err) {
      playScanErrorTone();
      showToast(err.message, true);
    }
  }
  document.getElementById("posSearchInput")?.addEventListener("input", () => {
    if (posSearchDebounce) clearTimeout(posSearchDebounce);
    posSearchDebounce = setTimeout(() => loadPosCatalog(), 220);
  });
  document.getElementById("posSearchInput")?.addEventListener("keydown", async e => {
    if (e.key === "Enter") {
      e.preventDefault();
      if (posSearchDebounce) clearTimeout(posSearchDebounce);
      const val = e.target.value.trim();
      if (!val) return;
      e.target.value = "";
      await lookupAndAddPosCode(val);
      loadPosCatalog();
    }
  });
  document.getElementById("posCatFilter")?.addEventListener("change", loadPosCatalog);
  document.getElementById("btnClearCart")?.addEventListener("click", () => {
    posCart = [];
    lastAddedPosProductId = null;
    renderPosCart(false);
    renderPosGrid();
    syncPosFeedbackWithCart();
  });
  document.getElementById("btnPosJumpToCartFromCam")?.addEventListener("click", scrollToPosInvoice);
  document.getElementById("btnFloatingJumpInvoice")?.addEventListener("click", scrollToPosInvoice);
  document.getElementById("btnPosToggleCam")?.addEventListener("click", async () => {
    const wrap = document.getElementById("posCameraWrap");
    if (!wrap) return;
    wrap.style.display = "block";
    await startCameraScanner("posCameraReader", async code => {
      await lookupAndAddPosCode(code);
    }, {
      onClose: () => { wrap.style.display = "none"; }
    });
  });
  document.getElementById("posScanFile")?.addEventListener("change", async e => {
    const file = e.target.files?.[0];
    if (!file || !window.AslyTurboScanner) return;
    try {
      const decoded = await window.AslyTurboScanner.scanFile(file);
      await lookupAndAddPosCode(decoded);
    } catch (_) {
      playScanErrorTone();
      showToast(tr("لم يتم التعرف على باركود واضح في الصورة", "Could not detect a clear barcode in the selected image"), true);
    }
    e.target.value = "";
  });
  document.getElementById("btnPosCloseCam")?.addEventListener("click", () => stopAllCameras());
  document.getElementById("btnCompleteSale")?.addEventListener("click", async () => {
    if (!posCart.length) {
      showToast(tr("أضف منتجاً واحداً على الأقل لإصدار الفاتورة", "Add at least one item to issue an invoice"), true);
      return;
    }
    const invalidItem = posCart.find(i => i.unit_sold_price + .001 < i.min_sell_price);
    if (invalidItem) {
      showToast(tr(`مرفوض! سعر "${invalidItem.name}" أقل من الحد الأدنى المسموح (${fmtMoney(invalidItem.min_sell_price)})`, `Rejected! "${invalidItem.name}" is priced below floor (${fmtMoney(invalidItem.min_sell_price)})`), true);
      renderPosCart();
      return;
    }
    const btn = document.getElementById("btnCompleteSale");
    const origText = btn.textContent;
    btn.disabled = true;
    btn.textContent = tr("جاري حفظ البيعة وإصدار الفاتورة...", "Saving sale & generating invoice...");
    try {
      const res = await apiFetch("api/pos.php", {
        method: "POST",
        json: {
          action: "checkout",
          customer_name: document.getElementById("posCustomerName").value.trim(),
          customer_phone: document.getElementById("posCustomerPhone").value.trim(),
          payment_method: document.getElementById("posPaymentMethod").value,
          notes: document.getElementById("posInvoiceNotes").value.trim(),
          items: posCart
        }
      });
      showToast(res.message);
      posCart = [];
      lastAddedPosProductId = null;
      document.getElementById("posCustomerName").value = "";
      document.getElementById("posCustomerPhone").value = "";
      document.getElementById("posInvoiceNotes").value = "";
      renderPosCart(false);
      syncPosFeedbackWithCart();
      loadPosCatalog();
      openInvoicePreviewModal(res.invoice, res.items);
    } catch (err) {
      showToast(err.message, true);
    } finally {
      btn.disabled = false;
      btn.textContent = origText;
    }
  });
  function openInvoicePreviewModal(invoice, items) {
    activeInvoiceData = {
      invoice: invoice,
      items: items
    };
    const st = CFG.store || {};
    const payLabels = EN ? {
      cash: "Cash",
      vodafone_cash: "Vodafone Cash / Wallet",
      instapay: "InstaPay",
      card: "Bank Card"
    } : {
      cash: "نقدي (كاش)",
      vodafone_cash: "فودافون كاش / محفظة",
      instapay: "إنستا باي (InstaPay)",
      card: "بطاقة بنكية"
    };
    const alignStart = EN ? "left" : "right";
    const alignEnd = EN ? "right" : "left";
    const rowsHtml = (items || []).map((it, idx) => `\n      <tr style="background:${idx % 2 === 1 ? "#faf9f6" : "#ffffff"};">\n        <td style="padding:10px 12px;border-bottom:1px solid #eaeef2;">${idx + 1}</td>\n        <td style="padding:10px 12px;border-bottom:1px solid #eaeef2;">\n          <strong style="color:#1e293b;">${esc(it.product_name)}</strong>\n          ${it.product_barcode ? `<div style="font-size:11px;color:#64748b;direction:ltr;text-align:${alignStart};">${esc(it.product_barcode)}</div>` : ""}\n        </td>\n        <td style="padding:10px 12px;border-bottom:1px solid #eaeef2;font-size:12px;">\n          ${it.serial_imei ? `<div>S/N: ${esc(it.serial_imei)}</div>` : ""}\n          <div style="color:#0d9499;font-weight:700;">${esc(it.warranty_text || "")}</div>\n        </td>\n        <td style="padding:10px 12px;border-bottom:1px solid #eaeef2;">${it.quantity}</td>\n        <td style="padding:10px 12px;border-bottom:1px solid #eaeef2;">${fmtMoney(it.unit_sold_price)}</td>\n        <td style="padding:10px 12px;border-bottom:1px solid #eaeef2;font-weight:800;color:#1e293b;">${fmtMoney(it.subtotal)}</td>\n      </tr>\n    `).join("");
    const capture = document.getElementById("modalInvoiceCapture");
    capture.innerHTML = `\n      <div style="background:linear-gradient(135deg,#effafa 0%,#ffffff 55%,#fffbf0 100%);padding:22px 26px;border-bottom:3px solid #e4b453;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:14px;">\n        <div>\n          <img src="${esc(st.logoUrl || "")}" alt="ASLY Tech Store" style="height:54px;object-fit:contain;">\n          <div style="font-size:12px;color:#64748b;margin-top:4px;">${esc(st.address || "")}</div>\n        </div>\n        <div style="text-align:${alignEnd};">\n          <div style="font-size:11px;color:#c58b24;font-weight:800;letter-spacing:1px;">${tr("فاتورة مبيعات معتمدة", "OFFICIAL SALES INVOICE")}</div>\n          <div style="font-size:19px;font-weight:900;color:#0d9499;direction:ltr;">${esc(invoice.invoice_number)}</div>\n          <div style="font-size:12px;color:#64748b;direction:ltr;">${esc(invoice.created_at)}</div>\n        </div>\n      </div>\n\n      <div style="padding:22px 26px;color:#1e293b;background:#ffffff;">\n        <div style="display:grid;grid-template-columns:repeat(2,1fr);gap:10px;background:#faf9f6;padding:14px 16px;border-radius:14px;border:1px solid #eaeef2;font-size:13px;margin-bottom:16px;">\n          <div><strong>${tr("العميل:", "Customer:")}</strong> ${esc(invoice.customer_name)}</div>\n          <div><strong>${tr("الهاتف:", "Phone:")}</strong> <span style="direction:ltr;display:inline-block;">${esc(invoice.customer_phone || "—")}</span></div>\n          <div><strong>${tr("طريقة الدفع:", "Payment:")}</strong> ${esc(payLabels[invoice.payment_method] || invoice.payment_method)}</div>\n          <div><strong>${tr("مسؤول المبيعات:", "Sales Rep:")}</strong> ${esc(invoice.sold_by_name)}</div>\n        </div>\n\n        <table style="width:100%;border-collapse:collapse;font-size:13px;margin-bottom:16px;">\n          <thead>\n            <tr style="background:#effafa;color:#0d9499;border-bottom:2px solid #d5f2f4;">\n              <th style="padding:10px 12px;text-align:${alignStart};">#</th>\n              <th style="padding:10px 12px;text-align:${alignStart};">${tr("المنتج / البيان", "Product / Description")}</th>\n              <th style="padding:10px 12px;text-align:${alignStart};">${tr("السيريال / الضمان", "Serial / Warranty")}</th>\n              <th style="padding:10px 12px;text-align:${alignStart};">${tr("الكمية", "Qty")}</th>\n              <th style="padding:10px 12px;text-align:${alignStart};">${tr("سعر الوحدة", "Unit Price")}</th>\n              <th style="padding:10px 12px;text-align:${alignStart};">${tr("الإجمالي", "Subtotal")}</th>\n            </tr>\n          </thead>\n          <tbody>${rowsHtml}</tbody>\n        </table>\n\n        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:14px;padding-top:14px;border-top:2px solid #d5f2f4;">\n          <div style="max-width:410px;font-size:12px;color:#64748b;">\n            ${invoice.notes ? `<div style="margin-bottom:4px;color:#1e293b;"><strong>${tr("ملاحظات:", "Notes:")}</strong> ${esc(invoice.notes)}</div>` : ""}\n            <div><i class="fa-solid fa-shield-halved" style="color:#0d9499;margin-inline-end:4px;"></i>${esc(st.footerNote || "")}</div>\n          </div>\n          <div style="background:linear-gradient(135deg,#effafa,#fffbf0);padding:12px 22px;border-radius:14px;border:1.5px solid #e4b453;text-align:center;">\n            <div style="font-size:11px;color:#c58b24;font-weight:800;">${tr("الإجمالي المدفوع", "Total Paid")}</div>\n            <div style="font-size:21px;font-weight:900;color:#0d9499;">${fmtMoney(invoice.total_amount)}</div>\n          </div>\n        </div>\n\n        <div style="margin-top:16px;padding-top:10px;border-top:1px dashed #d5f2f4;display:flex;justify-content:space-between;font-size:12px;color:#64748b;">\n          <span><strong style="color:#1e293b;">${esc(st.nameAr)} | ${esc(st.nameEn)}</strong></span>\n          <span style="direction:ltr;font-weight:800;color:#0d9499;"><i class="fa-solid fa-phone" style="margin-inline-end:4px;"></i>${esc(st.primaryPhone)}${st.secondaryPhone ? " | " + esc(st.secondaryPhone) : ""}</span>\n        </div>\n      </div>\n    `;
    window.openModal("invoiceModal");
  }
  window.openSavedInvoice = async id => {
    try {
      const res = await apiFetch(`api/pos.php?action=invoice&id=${id}`);
      openInvoicePreviewModal(res.invoice, res.items);
    } catch (err) {
      showToast(err.message, true);
    }
  };
  async function ensureHtml2Canvas() {
    if (typeof window.html2canvas === "function") return true;
    if (typeof window.AslyLazy !== "function") return false;
    try {
      await window.AslyLazy(apiUrl("assets/vendor/html2canvas.min.js"));
      return typeof window.html2canvas === "function";
    } catch (_) {
      return false;
    }
  }
  async function generateInvoiceCanvas() {
    const el = document.getElementById("modalInvoiceCapture");
    const ready = await ensureHtml2Canvas();
    if (!ready) throw new Error(tr("تعذر تجهيز الصورة، جرّب تاني", "Could not prepare the image, try again"));
    return await window.html2canvas(el, {
      scale: 2,
      useCORS: true,
      backgroundColor: "#ffffff"
    });
  }
  document.getElementById("btnModalInvoicePng")?.addEventListener("click", async e => {
    if (!activeInvoiceData) return;
    const btn = e.currentTarget;
    const orig = btn.innerHTML;
    btn.disabled = true;
    btn.textContent = "...";
    try {
      const canvas = await generateInvoiceCanvas();
      const a = document.createElement("a");
      a.download = `${activeInvoiceData.invoice.invoice_number}.png`;
      a.href = canvas.toDataURL("image/png");
      a.click();
      showToast(tr("تم تحميل صورة الفاتورة عالية الدقة بنجاح!", "Invoice PNG image downloaded!"));
    } finally {
      btn.disabled = false;
      btn.innerHTML = orig;
    }
  });
  document.getElementById("btnModalInvoiceWhatsapp")?.addEventListener("click", async e => {
    if (!activeInvoiceData) return;
    const {invoice: invoice, items: items} = activeInvoiceData;
    const btn = e.currentTarget;
    const orig = btn.innerHTML;
    btn.disabled = true;
    btn.textContent = "...";
    try {
      const canvas = await generateInvoiceCanvas();
      const blob = await new Promise(resolve => canvas.toBlob(resolve, "image/png"));
      const file = new File([ blob ], `${invoice.invoice_number}.png`, {
        type: "image/png"
      });
      const lines = (items || []).map(i => `- ${i.product_name} (x${i.quantity}) — ${fmtMoney(i.subtotal)}`).join("\n");
      const textMsg = EN ? `Hello ${invoice.customer_name},\nThank you for choosing *${CFG.store.nameEn}*\n\n*Invoice:* ${invoice.invoice_number}\n${lines}\n*Total Paid:* ${fmtMoney(invoice.total_amount)}\n\nDigital Invoice (PNG & Print):\n${invoice.public_url}` : `مرحباً أستاذ/ ${invoice.customer_name}\nشكراً لتشريفكم *${CFG.store.nameAr} (${CFG.store.nameEn})*\n\n*فاتورة رقم:* ${invoice.invoice_number}\n${lines}\n*الإجمالي المدفوع:* ${fmtMoney(invoice.total_amount)}\n\nرابط الفاتورة الرقمية للتحميل كصورة أو الطباعة:\n${invoice.public_url}`;
      if (navigator.canShare && navigator.canShare({
        files: [ file ]
      }) && !invoice.customer_phone) {
        await navigator.share({
          title: `Invoice ${invoice.invoice_number}`,
          text: textMsg,
          files: [ file ]
        });
      } else {
        const a = document.createElement("a");
        a.download = `${invoice.invoice_number}.png`;
        a.href = canvas.toDataURL("image/png");
        a.click();
        let waPhone = normalizeWa(invoice.customer_phone || "");
        if (!waPhone) {
          const entered = prompt(tr("أدخل رقم واتساب العميل لإرسال الفاتورة مباشرة:", "Enter customer WhatsApp number:"), "010");
          waPhone = normalizeWa(entered || "");
        }
        const waUrl = waPhone ? `https://wa.me/${waPhone}?text=${encodeURIComponent(textMsg)}` : `https://wa.me/?text=${encodeURIComponent(textMsg)}`;
        window.open(waUrl, "_blank");
        showToast(tr("تم تحميل صورة الفاتورة وفتح محادثة واتساب العميل!", "Invoice PNG saved & WhatsApp chat opened!"));
      }
    } catch (err) {
      showToast(err.message, true);
    } finally {
      btn.disabled = false;
      btn.textContent = orig;
    }
  });
  document.getElementById("btnModalInvoicePrint")?.addEventListener("click", () => {
    const el = document.getElementById("modalInvoiceCapture");
    if (el && activeInvoiceData) {
      printHtmlSnippet(`Invoice ${activeInvoiceData.invoice.invoice_number}`, el.outerHTML);
    }
  });
  function isAslyCode(code) {
    return /^ASLY/i.test((code || "").toUpperCase());
  }
  function syncSlimCodeStrip() {
    const codeEl = document.getElementById("slimCodeText");
    const typeEl = document.getElementById("slimCodeType");
    const code = (document.getElementById("prodBarcode")?.value || "").trim();
    if (codeEl) codeEl.textContent = code || "—";
    if (typeEl) typeEl.textContent = isAslyCode(code) ? "QR" : "BARCODE";
  }
  function updateLiveStickerPreview() {
    syncSlimCodeStrip();
    const code = document.getElementById("prodBarcode")?.value.trim() || "";
    const name = document.getElementById("prodName")?.value.trim() || document.getElementById("prodNameEn")?.value.trim() || "ASLY TECH STORE";
    const nameEl = document.getElementById("stickerProdName");
    const txtEl = document.getElementById("stickerCodeText");
    if (nameEl) nameEl.textContent = name;
    if (txtEl) txtEl.textContent = code || "—";
    renderBarcodeInto(document.getElementById("stickerBarcodeSvg"), code);
  }
  function updateLiveProfitHint() {
    const hint = document.getElementById("liveProfitHint");
    if (!hint) return;
    const buy = parseFloat(document.getElementById("prodPurchasePrice")?.value) || 0;
    const sell = parseFloat(document.getElementById("prodSellPrice")?.value) || 0;
    const minSell = parseFloat(document.getElementById("prodMinSellPrice")?.value) || 0;
    if (sell > 0) {
      const pNormal = sell - buy;
      const pMin = minSell - buy;
      hint.innerHTML = tr(`<i class="fa-solid fa-chart-line"></i> ربح البيع الأساسي: <strong>${fmtMoney(pNormal)}</strong> | صافي الربح عند أقل سعر مسموح: <strong>${fmtMoney(pMin)}</strong>`, `<i class="fa-solid fa-chart-line"></i> List Profit: <strong>${fmtMoney(pNormal)}</strong> | Profit at Floor Price: <strong>${fmtMoney(pMin)}</strong>`);
    } else {
      hint.textContent = "";
    }
  }
  if (IS_ADMIN) {
    [ "prodBarcode", "prodName", "prodNameEn" ].forEach(id => {
      document.getElementById(id)?.addEventListener("input", updateLiveStickerPreview);
    });
    [ "prodPurchasePrice", "prodSellPrice", "prodMinSellPrice" ].forEach(id => {
      document.getElementById(id)?.addEventListener("input", updateLiveProfitHint);
    });
    document.getElementById("btnGenerateAutoQr")?.addEventListener("click", async () => {
      try {
        const cat = document.getElementById("prodCategory").value;
        const res = await apiFetch(`api/scanner.php?action=generate_code&category=${encodeURIComponent(cat)}`);
        document.getElementById("prodBarcode").value = res.code;
        document.getElementById("prodCodeType").value = "qr";
        document.getElementById("existingProdAlert").style.display = "none";
        syncSlimCodeStrip();
        updateLiveStickerPreview();
        resetScanQtyBar();
        const idGen = document.getElementById("prodId");
        if (idGen) idGen.value = "0";
        showStage("form", "price");
        showToast(tr(`تم توليد رمز QR جديد: ${res.code}`, `Generated new QR code: ${res.code}`));
      } catch (err) {
        showToast(err.message, true);
      }
    });
    const stageScan = document.getElementById("stageScan");
    const stageForm = document.getElementById("stageForm");
    const stageDone = document.getElementById("stageDone");
    const flowDots = Array.prototype.slice.call(document.querySelectorAll("[data-flow-dot]"));
    const scanQtyBar = document.getElementById("scanQtyBar");
    const scanQtyInput = document.getElementById("scanQtyInput");
    const scanQtyExisting = document.getElementById("scanQtyExisting");
    const scanQtyPreview = document.getElementById("scanQtyPreview");
    let scannedExistingProduct = null;

    const addStagePrice = document.getElementById("addStagePrice");
    const addStagePhoto = document.getElementById("addStagePhoto");
    let currentStage = "scan";

    function showSubStage(name) {
      if (addStagePrice) addStagePrice.style.display = name === "price" ? "block" : "none";
      if (addStagePhoto) addStagePhoto.style.display = name === "photo" ? "block" : "none";
    }

    function showStage(name, sub) {
      currentStage = name;
      const target = name === "photo" ? "form" : name;
      [["scan", stageScan], ["form", stageForm], ["done", stageDone]].forEach(([key, el]) => {
        if (!el) return;
        el.style.display = key === target ? "block" : "none";
      });
      if (name === "form") showSubStage(sub || "price");
      if (name === "photo") showSubStage("photo");
      const order = ["scan", "price", "photo", "done"];
      const dotName = name === "form" ? (sub || "price") : name;
      const idx = order.indexOf(dotName);
      flowDots.forEach(dot => {
        const dotIdx = order.indexOf(dot.getAttribute("data-flow-dot"));
        dot.classList.toggle("is-current", dotIdx === idx);
        dot.classList.toggle("is-done", dotIdx < idx);
      });
    }

    function setQtyPreview() {
      const base = Number(scannedExistingProduct?.quantity || 0);
      const add = Math.max(1, parseInt(scanQtyInput?.value, 10) || 1);
      if (scanQtyPreview) scanQtyPreview.textContent = String(base + add);
    }

    document.querySelectorAll("[data-qty-step]").forEach(btn => {
      btn.addEventListener("click", () => {
        if (!scanQtyInput) return;
        const delta = parseInt(btn.getAttribute("data-qty-step"), 10) || 0;
        const next = Math.max(1, (parseInt(scanQtyInput.value, 10) || 1) + delta);
        scanQtyInput.value = String(next);
        setQtyPreview();
      });
    });
    scanQtyInput?.addEventListener("input", setQtyPreview);

    function resetScanQtyBar() {
      scannedExistingProduct = null;
      if (scanQtyBar) scanQtyBar.style.display = "none";
      if (scanQtyInput) scanQtyInput.value = "1";
    }

    function fillNewProductForm(code) {
      document.getElementById("prodBarcode").value = code || "";
      document.getElementById("prodCodeType").value = isAslyCode(code) ? "qr" : "barcode";
      document.getElementById("prodId").value = "0";
      const nameField = document.getElementById("prodName");
      if (nameField) nameField.value = "";
      ["prodPurchasePrice", "prodSellPrice", "prodMinSellPrice"].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.value = "";
      });
      const qtyField = document.getElementById("prodQuantity");
      if (qtyField) qtyField.value = "1";
      syncSlimCodeStrip();
      updateLiveStickerPreview();
      updateLiveProfitHint();
    }

    async function handleAddProductScan(rawCode) {
      const code = normalizeScannedCode(rawCode, true);
      if (!code) return;
      document.getElementById("prodBarcode").value = code;
      document.getElementById("prodCodeType").value = isAslyCode(code) ? "qr" : "barcode";
      syncSlimCodeStrip();
      updateLiveStickerPreview();
      pulseScannerPill();
      const mount = document.getElementById("addProdCameraReader");
      if (mount) mount.innerHTML = `<div class="add-scan-check"><i class="fa-solid fa-spinner fa-spin"></i> ${tr("جاري فحص الكود...", "Checking...")}</div>`;
      try {
        const check = await apiFetch(`api/scanner.php?action=lookup&code=${encodeURIComponent(code)}`);
        const alertEl = document.getElementById("existingProdAlert");
        if (check.found && check.product) {
          playScanBeep();
          scannedExistingProduct = check.product;
          stopCameraScanner("addProdCameraReader");
          resetScanButtons();
          if (alertEl) {
            alertEl.style.display = "block";
            alertEl.innerHTML = `<i class="fa-solid fa-triangle-exclamation"></i> <strong>${esc(check.product.name)}</strong>`;
          }
          if (scanQtyBar) scanQtyBar.style.display = "block";
          if (scanQtyExisting) scanQtyExisting.textContent = String(check.product.quantity);
          if (scanQtyInput) scanQtyInput.value = "1";
          setQtyPreview();
          showStage("form", "price");
        } else {
          playScanBeep();
          stopCameraScanner("addProdCameraReader");
          resetScanButtons();
          resetScanQtyBar();
          if (alertEl) alertEl.style.display = "none";
          fillNewProductForm(code);
          showStage("form", "price");
          window.setTimeout(() => document.getElementById("prodName")?.focus(), 300);
        }
      } catch (err) {
        showToast(err.message || tr("تعذر فحص الكود", "Could not check the code"), true);
        showStage("form", "price");
      }
    }

    let addCamBusy = false;
    async function startAddCam() {
      if (addCamBusy) return;
      addCamBusy = true;
      const btn = document.getElementById("btnStartAddCam");
      if (btn) btn.disabled = true;
      try {
        const mount = document.getElementById("addProdCameraReader");
        if (mount) mount.innerHTML = `<div class="add-scan-check"><i class="fa-solid fa-spinner fa-spin"></i> ${tr("جاري تشغيل الكاميرا...", "Opening camera...")}</div>`;
        await startCameraScanner("addProdCameraReader", async code => {
          await handleAddProductScan(code);
        }, { onClose: () => resetScanButtons() });
      } finally {
        addCamBusy = false;
        if (btn) {
          btn.disabled = false;
          btn.style.display = "";
        }
      }
    }

    document.getElementById("btnStartAddCam")?.addEventListener("click", startAddCam);

    document.getElementById("btnToPhotoStep")?.addEventListener("click", () => {
      const sellEl = document.getElementById("prodSellPrice");
      const sell = parseFloat(sellEl?.value) || 0;
      if (sell <= 0) {
        showToast(tr("ادخل سعر البيع أولاً", "Enter the selling price first"), true);
        sellEl?.focus();
        return;
      }
      showStage("photo");
    });
    document.getElementById("btnBackToPrice")?.addEventListener("click", () => showStage("form", "price"));
    document.getElementById("btnSkipPhotoStep")?.addEventListener("click", () => {
      const form = document.getElementById("productSaveForm");
      if (form) form.requestSubmit();
    });

    async function applyQtyTopUp() {
      if (!scannedExistingProduct) return;
      const addQty = Math.max(1, parseInt(scanQtyInput?.value, 10) || 1);
      const targetId = Number(scannedExistingProduct.id);
      const btn = document.getElementById("btnApplyQty");
      if (btn) {
        btn.disabled = true;
        btn.innerHTML = `<i class="fa-solid fa-spinner fa-spin"></i> ${tr("جاري الحفظ...", "Saving...")}`;
      }
      try {
        const fd = new FormData();
        fd.set("action", "save");
        fd.set("id", String(targetId));
        fd.set("barcode", scannedExistingProduct.barcode || "");
        fd.set("code_type", scannedExistingProduct.code_type || "qr");
        fd.set("name", scannedExistingProduct.name || "");
        fd.set("name_en", scannedExistingProduct.name_en || "");
        fd.set("category", scannedExistingProduct.category || "accessories");
        fd.set("condition_status", scannedExistingProduct.condition_status || "new");
        fd.set("brand", scannedExistingProduct.brand || "");
        fd.set("specs", scannedExistingProduct.specs || "");
        fd.set("specs_en", scannedExistingProduct.specs_en || "");
        fd.set("description", scannedExistingProduct.description || "");
        fd.set("purchase_price", String(scannedExistingProduct.purchase_price ?? 0));
        fd.set("sell_price", String(scannedExistingProduct.sell_price ?? 0));
        fd.set("min_sell_price", String(scannedExistingProduct.min_sell_price ?? 0));
        fd.set("low_stock_threshold", String(scannedExistingProduct.low_stock_threshold ?? 2));
        fd.set("warranty_default", scannedExistingProduct.warranty_default || "");
        fd.set("show_on_landing", String(scannedExistingProduct.show_on_landing ?? 0));
        fd.set("is_featured", String(scannedExistingProduct.is_featured ?? 0));
        fd.set("quantity", String(Number(scannedExistingProduct.quantity || 0) + addQty));
        const res = await apiFetch("api/products.php", { method: "POST", body: fd });
        const confirm = await apiFetch(`api/scanner.php?action=lookup&code=${encodeURIComponent(scannedExistingProduct.barcode || "")}`);
        const finalQty = confirm.found && confirm.product ? confirm.product.quantity : Number(scannedExistingProduct.quantity || 0) + addQty;
        playScanBeep();
        showToast(res.message || tr("تم تحديث الكمية", "Stock updated"));
        showDone(
          tr("تمت زيادة الكمية", "Stock increased"),
          tr(`أضفنا ${addQty} قطعة إلى ${scannedExistingProduct.name}`, `Added ${addQty} unit(s) to ${scannedExistingProduct.name}`),
          `<strong>${esc(scannedExistingProduct.name)}</strong><br><span style="font-size:0.84rem;">${tr("المتاح الآن بالمخزن", "Now in stock")}: <strong>${finalQty}</strong> ${tr("قطعة", "unit(s)")}</span>`
        );
        loadInventoryTable();
      } catch (err) {
        playScanErrorTone();
        showToast(err.message, true);
      } finally {
        if (btn) {
          btn.disabled = false;
          btn.innerHTML = `<i class="fa-solid fa-plus"></i> ${tr("أضف الكمية وامسح العنصر التالي", "Add and scan next")}`;
        }
      }
    }
    document.getElementById("btnApplyQty")?.addEventListener("click", applyQtyTopUp);
    scanQtyInput?.addEventListener("keydown", e => {
      if (e.key !== "Enter") return;
      e.preventDefault();
      applyQtyTopUp();
    });

    function showDone(title, text, summaryHtml) {
      const t = document.getElementById("addDoneTitle");
      const d = document.getElementById("addDoneText");
      const sum = document.getElementById("addDoneSummary");
      if (t) t.textContent = title;
      if (d) d.textContent = text;
      if (sum) sum.innerHTML = summaryHtml || "";
      stopCameraScanner("addProdCameraReader");
      resetScanButtons();
      resetScanQtyBar();
      showStage("done");
    }

    const imgCaptureBtn = document.getElementById("btnCaptureProdImage");
    const imgCaptureInput = document.getElementById("prodImageCapture");
    const imgFileInput = document.getElementById("prodImageInput");
    const imgPreview = document.getElementById("prodImagePreview");
    const imgThumb = document.getElementById("prodImagePreviewThumb");
    const imgName = document.getElementById("prodImagePreviewName");

    function showImagePreview(label) {
      if (!imgPreview) return;
      if (imgName) imgName.textContent = label || "";
      imgPreview.classList.add("visible");
    }

    let capturedProdFile = null;
    const camOverlay = document.getElementById("prodCamOverlay");
    const camVideo = document.getElementById("prodCamVideo");
    const camCanvas = document.getElementById("prodCamCanvas");
    let camStream = null;

    function stopProdCam() {
      if (camStream) {
        camStream.getTracks().forEach(t => t.stop());
        camStream = null;
      }
      if (camVideo) camVideo.srcObject = null;
      camOverlay?.classList.remove("visible");
    }

    async function openProdCam() {
      if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        if (imgCaptureInput) {
          imgCaptureInput.value = "";
          imgCaptureInput.click();
        }
        return;
      }
      try {
        stopProdCam();
        camStream = await navigator.mediaDevices.getUserMedia({
          video: { facingMode: { ideal: "environment" }, width: { ideal: 1280 }, height: { ideal: 1280 } },
          audio: false
        });
        if (camVideo) {
          camVideo.srcObject = camStream;
          await camVideo.play().catch(() => {});
        }
        camOverlay?.classList.add("visible");
      } catch (err) {
        stopProdCam();
        if (imgCaptureInput) {
          imgCaptureInput.value = "";
          imgCaptureInput.click();
        }
      }
    }

    imgCaptureBtn?.addEventListener("click", openProdCam);
    document.getElementById("btnProdCamClose")?.addEventListener("click", stopProdCam);

    document.getElementById("btnProdCamShot")?.addEventListener("click", async () => {
      if (!camVideo || !camCanvas) return;
      const w = camVideo.videoWidth || 960;
      const h = camVideo.videoHeight || 960;
      camCanvas.width = w;
      camCanvas.height = h;
      camCanvas.getContext("2d").drawImage(camVideo, 0, 0, w, h);
      const blob = await new Promise(res => camCanvas.toBlob(res, "image/jpeg", 0.9));
      if (!blob) {
        showToast(tr("تعذر التقاط الصورة، جرّب تاني", "Could not capture, please retry"), true);
        return;
      }
      const file = new File([blob], `product-${Date.now()}.jpg`, { type: "image/jpeg" });
      capturedProdFile = file;
      if (imgCaptureInput && window.DataTransfer) {
        const dt = new DataTransfer();
        dt.items.add(file);
        imgCaptureInput.files = dt.files;
      }
      if (imgThumb) imgThumb.src = URL.createObjectURL(blob);
      if (imgFileInput) imgFileInput.value = "";
      showImagePreview(tr("صورة بالكاميرا", "Camera photo") + " — " + file.name);
      stopProdCam();
      showToast(tr("تم التقاط صورة المنتج", "Product photo captured"));
    });

    imgCaptureInput?.addEventListener("change", e => {
      const file = e.target.files && e.target.files[0];
      if (!file) return;
      if (imgThumb) imgThumb.src = URL.createObjectURL(file);
      if (imgFileInput) imgFileInput.value = "";
      showImagePreview(tr("صورة بالكاميرا", "Camera photo") + " — " + file.name);
      showToast(tr("تم التقاط صورة المنتج", "Product photo captured"));
    });

    imgFileInput?.addEventListener("change", e => {
      const file = e.target.files && e.target.files[0];
      if (!file) return;
      capturedProdFile = null;
      if (imgThumb) imgThumb.src = URL.createObjectURL(file);
      if (imgCaptureInput) imgCaptureInput.value = "";
      showImagePreview(tr("صورة من الملفات", "Selected file") + " — " + file.name);
    });

    document.getElementById("btnClearProdImage")?.addEventListener("click", () => {
      capturedProdFile = null;
      if (imgFileInput) imgFileInput.value = "";
      if (imgCaptureInput) imgCaptureInput.value = "";
      if (imgThumb) imgThumb.removeAttribute("src");
      imgPreview?.classList.remove("visible");
    });

    document.getElementById("btnSkipScan")?.addEventListener("click", async () => {
      const typed = window.prompt(tr("اكتب الكود الموجود على المنتج:", "Type the code printed on the product:"));
      if (!typed) return;
      const clean = typed.trim();
      if (!clean) return;
      await handleAddProductScan(clean);
    });

    document.getElementById("btnPrintCurrentSticker")?.addEventListener("click", () => {
      const code = document.getElementById("prodBarcode")?.value || "";
      const nm = document.getElementById("prodName")?.value || document.getElementById("stickerProdName")?.textContent || "";
      if (!code) {
        showToast(tr("لا يوجد كود لطباعته بعد", "No code to print yet"), true);
        return;
      }
      renderBarcodeInto(document.getElementById("modalStickerBarcode"), code);
      const nameEl = document.getElementById("modalStickerName");
      const codeEl = document.getElementById("modalStickerCode");
      if (nameEl) nameEl.textContent = nm;
      if (codeEl) codeEl.textContent = code;
      window.openModal("stickerModal");
    });

    window.AslyAddFlow = { stage: showStage, clear: clearProductFormState, resetQty: resetScanQtyBar };

    ["prodName", "prodSellPrice", "prodMinSellPrice", "prodPurchasePrice", "prodQuantity"].forEach(id => {
      document.getElementById(id)?.addEventListener("keydown", e => {
        if (e.key !== "Enter") return;
        e.preventDefault();
        const next = document.getElementById(id)?.dataset?.next;
        if (id === "prodQuantity") {
          document.getElementById("btnToPhotoStep")?.click();
          return;
        }
        if (next) document.getElementById(next)?.focus();
      });
    });

    document.getElementById("scanQtyInput")?.blur();

    document.querySelectorAll(".tab-panel input[type=text], .tab-panel input[type=number], .tab-panel input:not([type])").forEach(inp => {
      inp.addEventListener("keydown", e => {
        if (e.key !== "Enter") return;
        if (inp.closest("#quickManualForm, #posSearchInput, form#productSaveForm")) return;
        e.preventDefault();
        const focusables = Array.prototype.slice.call(
          inp.closest(".tab-panel")?.querySelectorAll("input:not([type=hidden]), select, textarea, button.btn-teal[type=button], button.btn-teal[type=submit]") || []
        ).filter(el => el.offsetParent !== null && !el.disabled);
        const i = focusables.indexOf(inp);
        if (i > -1 && focusables[i + 1]) focusables[i + 1].focus();
        else inp.blur();
      });
    });

    document.getElementById("btnScanNextProduct")?.addEventListener("click", () => {
      clearProductFormState();
      showStage("scan");
      window.setTimeout(startAddCam, 240);
    });

    document.getElementById("btnSeeInventory")?.addEventListener("click", () => {
      clearProductFormState();
      window.switchTab("inventory");
    });

    document.getElementById("btnBackToScan")?.addEventListener("click", () => {
      stopCameraScanner("addProdCameraReader");
      resetScanButtons();
      clearProductFormState();
      showStage("scan");
    });

    function clearProductFormState() {
      const form = document.getElementById("productSaveForm");
      if (form) form.reset();
      document.getElementById("prodId").value = "0";
      const bc = document.getElementById("prodBarcode");
      if (bc) bc.value = "";
      const ct = document.getElementById("prodCodeType");
      if (ct) ct.value = "qr";
      const cat = document.getElementById("prodCategory");
      if (cat) cat.value = "accessories";
      const cond = document.getElementById("prodCondition");
      if (cond) cond.value = "new";
      const qty = document.getElementById("prodQuantity");
      if (qty) qty.value = "1";
      document.getElementById("existingProdAlert").style.display = "none";
      const hint = document.getElementById("liveProfitHint");
      if (hint) hint.textContent = "";
      document.getElementById("btnClearProdImage")?.click();
      resetScanQtyBar();
      syncSlimCodeStrip();
      updateLiveStickerPreview();
    }

    window.populateProductForm = p => {
      if (!p) return;
      document.getElementById("prodId").value = p.id || 0;
      document.getElementById("prodBarcode").value = p.barcode || "";
      document.getElementById("prodCodeType").value = p.code_type || "qr";
      const set = (id, val) => {
        const el = document.getElementById(id);
        if (el) el.value = val;
      };
      set("prodName", p.name || "");
      set("prodNameEn", p.name_en || "");
      set("prodCategory", p.category || "accessories");
      set("prodCondition", p.condition_status || "new");
      set("prodBrand", p.brand || "");
      set("prodPurchasePrice", p.purchase_price ?? 0);
      set("prodSellPrice", p.sell_price ?? 0);
      set("prodMinSellPrice", p.min_sell_price ?? 0);
      set("prodQuantity", p.quantity ?? 1);
      set("prodLowStock", p.low_stock_threshold ?? 2);
      set("prodWarranty", p.warranty_default || "");
      set("prodSpecs", p.specs || "");
      set("prodSpecsEn", p.specs_en || "");
      set("prodDescription", p.description || "");
      set("prodShowLanding", Number(p.show_on_landing) === 1 ? "1" : "0");
      set("prodFeatured", Number(p.is_featured) === 1 ? "1" : "0");
      const alertBox = document.getElementById("existingProdAlert");
      if (alertBox) alertBox.style.display = "none";
      const qtyBar = document.getElementById("scanQtyBar");
      if (qtyBar) qtyBar.style.display = "none";
      scannedExistingProduct = null;
      syncSlimCodeStrip();
      updateLiveStickerPreview();
      updateLiveProfitHint();
      showStage("form", "price");
    };

    document.getElementById("productSaveForm")?.addEventListener("submit", async e => {
      e.preventDefault();
      const form = e.currentTarget;
      const fd = new FormData(form);
      const captured = document.getElementById("prodImageCapture");
      let photo = null;
      if (captured && captured.files && captured.files[0]) photo = captured.files[0];
      if (!photo && capturedProdFile) photo = capturedProdFile;
      if (photo) fd.set("image", photo, photo.name || "product.jpg");
      fd.set("action", "save");
      fd.set("show_on_landing", "0");
      fd.set("is_featured", "0");
      const pCat = document.getElementById("prodCategory");
      const pCond = document.getElementById("prodCondition");
      if (pCat) fd.set("category", pCat.value || "accessories");
      if (pCond) fd.set("condition_status", pCond.value || "new");
      if (ADDKIND.kind === "screen") {
        const sf = new FormData();
        sf.set("action", "save");
        sf.set("id", document.getElementById("prodId")?.value || "0");
        sf.set("barcode", (document.getElementById("prodBarcode")?.value || "").trim());
        sf.set("code_type", document.getElementById("prodCodeType")?.value || "qr");
        sf.set("name", (document.getElementById("prodName")?.value || "").trim());
        sf.set("name_en", (document.getElementById("prodNameEn")?.value || "").trim());
        sf.set("quality", document.getElementById("prodQuality")?.value || "standard");
        sf.set("shelf_code", document.getElementById("prodShelf")?.value || "");
        sf.set("drawer_label", document.getElementById("prodDrawer")?.value || "");
        sf.set("purchase_price", document.getElementById("prodPurchasePrice")?.value || "0");
        sf.set("sell_price", document.getElementById("prodSellPrice")?.value || "0");
        sf.set("min_sell_price", document.getElementById("prodMinSellPrice")?.value || "0");
        sf.set("quantity", document.getElementById("prodQuantity")?.value || "0");
        sf.set("low_stock_threshold", document.getElementById("prodLowStock")?.value || "3");
        sf.set("model_ids", ADDKIND.selected.map(m => m.id).join(","));
        try {
          const sres = await apiFetch("api/screens.php", { method: "POST", body: sf });
          showToast(sres.message);
          document.getElementById("prodBarcode").value = sres.barcode;
          updateLiveStickerPreview();
          const sName = (document.getElementById("prodName")?.value || "").trim();
          const sQty = document.getElementById("prodQuantity")?.value || "0";
          if (document.getElementById("prodId").value === "0") {
            showDone(
              tr("تم حفظ الاسكرينة", "Screen saved"),
              tr("الاسكرينة بقت على الرف وجاهزة للبيع.", "The screen is now on the shelf and ready to sell."),
              `<strong>${esc(sName)}</strong><br><span style="font-size:0.82rem;color:var(--db-muted);">${tr("تركب على", "Fits")}: <strong>${ADDKIND.selected.length}</strong> • ${tr("الكمية", "Qty")}: <strong>${esc(sQty)}</strong> • ${tr("الكود", "Code")}: <strong style="direction:ltr;display:inline-block;">${esc(sres.barcode || "")}</strong></span>`
            );
            loadInventoryTable();
            loadScreens();
          }
        } catch (err) {
          showToast(err.message, true);
        }
        return;
      }
      try {
        const res = await apiFetch("api/products.php", {
          method: "POST",
          body: fd
        });
        showToast(res.message);
        document.getElementById("prodBarcode").value = res.barcode;
        updateLiveStickerPreview();
        if (document.getElementById("prodId").value === "0") {
          const pName = (document.getElementById("prodName")?.value || "").trim();
          const pQty = document.getElementById("prodQuantity")?.value || "1";
          document.getElementById("btnClearProdImage")?.click();
          showDone(
            tr("تم حفظ المنتج", "Product saved"),
            tr("المنتج بقى داخل المخزون جاهز للبيع.", "The product is now in stock."),
            `<strong>${esc(pName)}</strong><br><span style="font-size:0.82rem;color:var(--db-muted);">${tr("الكمية", "Qty")}: <strong>${esc(pQty)}</strong> • ${tr("الكود", "Code")}: <strong style="direction:ltr;display:inline-block;">${esc(res.barcode || "")}</strong></span>`
          );
          loadInventoryTable();
        }
      } catch (err) {
        showToast(err.message, true);
      }
    });
  }
  const ADDKIND = {
    kind: "product",
    selected: [],
    models: [],
    shelves: []
  };

  function paintAddModelChips() {
    const wrap = document.getElementById("prodModelChips");
    if (!wrap) return;
    wrap.innerHTML = "";
    if (!ADDKIND.selected.length) {
      wrap.innerHTML = `<span class="scr-chip-empty">${tr("لسه مضفتش أجهزة", "No devices added yet")}</span>`;
      return;
    }
    ADDKIND.selected.forEach(m => {
      const el = scrChip(m.label, () => {
        ADDKIND.selected = ADDKIND.selected.filter(x => x.id !== m.id);
        paintAddModelChips();
      });
      wrap.appendChild(el);
    });
    const hidden = document.getElementById("prodModelIds");
    if (hidden) hidden.value = ADDKIND.selected.map(m => m.id).join(",");
  }

  function paintAddModelResults(list) {
    const box = document.getElementById("prodModelResults");
    if (!box) return;
    const chosen = new Set(ADDKIND.selected.map(x => x.id));
    const free = list.filter(m => !chosen.has(m.id)).slice(0, 12);
    box.innerHTML = free.map(m => `<button type="button" class="scr-model-option" data-add-model="${m.id}"><i class="fa-solid fa-plus"></i> ${esc(m.label)}</button>`).join("");
    box.querySelectorAll("[data-add-model]").forEach(btn => {
      btn.addEventListener("click", () => {
        const model = ADDKIND.models.find(m => m.id === Number(btn.getAttribute("data-add-model")));
        if (model && !ADDKIND.selected.some(x => x.id === model.id)) {
          ADDKIND.selected.push(model);
          paintAddModelChips();
          paintAddModelResults(ADDKIND.models);
        }
      });
    });
  }

  function setAddKind(kind) {
    ADDKIND.kind = kind;
    document.querySelectorAll(".prod-kind-btn").forEach(b => {
      b.classList.toggle("is-active", b.getAttribute("data-kind") === kind);
    });
    const isScreen = kind === "screen";
    const block = document.getElementById("prodScreenBlock");
    const place = document.getElementById("prodPlaceRow");
    if (block) block.style.display = isScreen ? "block" : "none";
    if (place) place.style.display = isScreen ? "grid" : "none";
    const cat = document.getElementById("prodCategory");
    if (cat) cat.value = isScreen ? "screens" : "accessories";
    if (!isScreen) {
      ADDKIND.selected = [];
      paintAddModelChips();
    }
  }

  async function initAddKind() {
    document.querySelectorAll(".prod-kind-btn").forEach(btn => {
      btn.addEventListener("click", () => setAddKind(btn.getAttribute("data-kind")));
    });
    try {
      const [modelsRes, shelvesRes] = await Promise.all([
        apiFetch("api/screens.php?action=models"),
        apiFetch("api/screens.php?action=shelves")
      ]);
      ADDKIND.models = modelsRes.models || [];
      ADDKIND.shelves = shelvesRes.shelves || [];
      const shelfSel = document.getElementById("prodShelfSelect");
      if (shelfSel) {
        shelfSel.innerHTML = `<option value="">${tr("بدون رف", "No shelf")}</option>` +
          ADDKIND.shelves.map(sh => `<option value="${esc(sh.shelf_code)}">${esc(sh.label)}</option>`).join("");
        shelfSel.addEventListener("change", () => {
          const hidden = document.getElementById("prodShelf");
          if (hidden) hidden.value = shelfSel.value;
        });
      }
      const drawerInput = document.getElementById("prodDrawerInput");
      drawerInput?.addEventListener("input", () => {
        const hidden = document.getElementById("prodDrawer");
        if (hidden) hidden.value = drawerInput.value.trim();
      });
      const search = document.getElementById("prodModelSearch");
      search?.addEventListener("input", () => {
        const q = search.value.trim().toLowerCase();
        const filtered = !q ? ADDKIND.models : ADDKIND.models.filter(m =>
          m.label.toLowerCase().includes(q) || String(m.model_name_ar || "").includes(q)
        );
        paintAddModelResults(filtered);
      });
      paintAddModelChips();
      paintAddModelResults(ADDKIND.models);
    } catch (_) {}
  }

  const SCR_PAGE_SIZE = 24;
  const SCR = {
    page: 1,
    total: 0,
    brand: "",
    type: "",
    lastQuery: "",
    lastList: [],
    types: [],
    brands: [],
    shelves: [],
    selected: [],
    missingOnly: false,
    currentModel: null,
    devicesFor: 0,
    deviceList: [],
    sizes: [],
    deviceModels: []
  };

  function scrTypeLabel(slug) {
    const t = SCR.types.find(x => x.slug === slug);
    return t ? t.label : slug;
  }

  function scrSizeText(screen) {
    const w = Number(screen.width_mm || 0).toFixed(1).replace(/\.0$/, "");
    const h = Number(screen.height_mm || 0).toFixed(1).replace(/\.0$/, "");
    return `${w} × ${h} mm`;
  }

  function screenShelfText(screen) {
    const v = String(screen.shelf_label || screen.place_label || "").trim();
    if (v && v !== "غير محدد" && v !== "Not placed") return v;
    return tr("مش محدد", "Not set");
  }

  function compatSummary(screen) {
    const models = screen.models || [];
    // the searched device sits first; the rest keeps the supplier sheet order
    const list = models.map(m => (m.source === "same_as" ? `${m.label} ⤴` : m.label));
    const total = Number(screen.model_count || list.length);
    const shown = list.slice(0, 5);
    return { list: shown, total, extra: Math.max(0, total - shown.length) };
  }

  /* one card per glass: the device, its drawer, and every type it comes in with its own price */
  function screenCardHtml(screen) {
    const types = (screen.types && screen.types.length)
      ? screen.types
      : [{ id: screen.id, type_slug: screen.type_slug, type_label: scrTypeLabel(screen.type_slug), sell_price: screen.sell_price, quantity: screen.quantity, is_low: screen.is_low, is_out: screen.is_out, barcode: screen.barcode, place_label: screen.place_label }];
    const low = types.every(t => Number(t.quantity) <= 0);
    const title = screen.card_title || screen.device_label || screen.first_model || scrTypeLabel(screen.type_slug);
    const compat = compatSummary(screen);
    const extra = compat.extra;
    const id = screen.id;
    const multi = types.length > 1;
    // كل نوع: مكانه في الرف + الكمية. مفيش سعر خالص على الكارت
    const rows = types.map(t => {
      const out = Number(t.quantity) <= 0;
      const place = String(t.shelf_label || t.place_label || "").trim();
      const placeText = place && place !== "غير محدد" && place !== "Not placed"
        ? esc(place) : tr("الرف لسه مش متحدد", "No shelf yet");
      return `
        <div class="scr-price-row${out ? " is-out" : ""}${t.is_low ? " is-low" : ""}"
             title="${esc(t.type_label)} — ${out ? tr("نفدت", "Out") : Number(t.quantity) + " " + tr("قطعة", "pcs")}">
          <span class="scr-price-type">${esc(t.type_label)}</span>
          <span class="scr-card-shelf"><i class="fa-solid fa-location-dot"></i> ${placeText}</span>
          <span class="scr-price-qty">${out ? `<i class="fa-solid fa-ban"></i>` : Number(t.quantity)}</span>
        </div>`;
    }).join("");
    return `
      <article class="scr-card${low ? " is-missing" : ""}" data-screen-id="${id}" data-group="${esc(screen.group_key || "")}">
        <div class="scr-card-top">
          ${screen.glass_no ? `<span class="scr-card-glass" title="${tr("رقم الزجاجة", "Glass number")}"><i class="fa-solid fa-hashtag"></i>${screen.glass_no}</span>` : ""}
          <span class="scr-card-type${multi ? " is-multi" : ""}">${multi ? `${types.length} ${tr("أنواع", "types")}` : esc(types[0].type_label)}</span>
          ${low ? `<span class="scr-card-flag">${tr("ناقص", "Missing")}</span>` : `<span class="scr-card-qty">${Number(screen.quantity || 0)} ${tr("قطعة", "pcs")}</span>`}
        </div>
        ${IS_ADMIN
          ? `<button type="button" class="scr-card-hit" data-scr-sell="${id}" data-type="${esc(types[0].type_slug)}" title="${esc(title)}">
               <span class="scr-card-name">${esc(title)}</span>
               <span class="scr-card-place"><i class="fa-solid fa-location-dot"></i> ${esc(screenShelfText(types[0]))} · ${esc(screen.size_label || scrSizeText(screen))}</span>
             </button>`
          : `<div class="scr-card-hit" title="${esc(title)}">
               <span class="scr-card-name">${esc(title)}</span>
               <span class="scr-card-place"><i class="fa-solid fa-location-dot"></i> ${esc(screenShelfText(types[0]))} · ${esc(screen.size_label || scrSizeText(screen))}</span>
             </div>`}
        <div class="scr-price-list">${rows}</div>
        <div class="scr-card-compat">
          <span class="scr-compat-line"><i class="fa-solid fa-link"></i> ${compat.list.length ? compat.list.map(n => esc(n)).join(" · ") + (extra > 0 ? ` <em>+${extra}</em>` : "") : esc(tr("مفيش أجهزة مربوطة", "No devices linked"))}</span>
          ${extra > 0 ? `<button type="button" class="scr-compat-toggle" data-scr-compat="${id}" aria-label="${tr("كل التوافقات", "All compatible devices")}"><i class="fa-solid fa-chevron-down"></i></button>` : ""}
        </div>
        ${compat.total > 0 ? `<div class="scr-compat-list" id="scrCompat${id}" style="display:none;"></div>` : ""}
        <div class="scr-card-actions">
          <button type="button" class="btn btn-ghost btn-sm" data-scr-devices="${id}"><i class="fa-solid fa-mobile-screen"></i> ${tr("الأجهزة", "Devices")} <b>${compat.total}</b></button>
          ${IS_ADMIN ? `<button type="button" class="btn btn-ghost btn-sm" data-scr-edit="${id}"><i class="fa-solid fa-pen"></i> ${tr("تعديل", "Edit")}</button>` : ""}
        </div>
      </article>
    `;
  }

  /** a card shows many types: the clicked one becomes the POS line (its own product, price and stock) */
  function sellScreenVariant(card, variant) {
    const productId = Number(variant.product_id || variant.id || card.product_id || card.id);
    const line = {
      id: productId,
      product_id: productId,
      barcode: variant.barcode || card.barcode,
      display_name: `${card.device_label || card.first_model || ""} · ${variant.type_label || ""}`.trim(),
      name: card.display_name || card.size_label || "",
      sell_price: Number(variant.sell_price || card.sell_price),
      min_sell_price: Number(variant.min_sell_price || card.min_sell_price),
      quantity: Number(variant.quantity || 0),
      image_path: card.image_path || ""
    };
    window.switchTab("pos");
    setTimeout(() => addToPosCart(line, { viaScan: true }), 120);
  }

  function paintScreenPager() {
    const bar = document.getElementById("scrPager");
    if (!bar) return;
    const pages = Math.max(1, Math.ceil(SCR.total / SCR_PAGE_SIZE));
    if (SCR.total <= SCR_PAGE_SIZE) {
      bar.innerHTML = SCR.total ? `<span class="scr-pager-info">${tr("عدد النتائج", "Results")}: <strong>${SCR.total}</strong></span>` : "";
      return;
    }
    bar.innerHTML = `
      <span class="scr-pager-info">${tr("صفحة", "Page")} <strong>${SCR.page}</strong> / ${pages} • ${tr("النتائج", "Results")}: <strong>${SCR.total}</strong></span>
      <div class="scr-pager-btns">
        <button type="button" class="btn btn-ghost btn-sm" data-scr-page="prev" ${SCR.page <= 1 ? "disabled" : ""}><i class="fa-solid fa-chevron-right"></i> ${tr("السابق", "Prev")}</button>
        <button type="button" class="btn btn-ghost btn-sm" data-scr-page="next" ${SCR.page >= pages ? "disabled" : ""}>${tr("التالي", "Next")} <i class="fa-solid fa-chevron-left"></i></button>
      </div>`;
    bar.querySelectorAll("[data-scr-page]").forEach(btn => {
      btn.addEventListener("click", () => {
        const dir = btn.getAttribute("data-scr-page");
        SCR.page = Math.max(1, SCR.page + (dir === "next" ? 1 : -1));
        loadScreens(SCR.lastQuery);
      });
    });
  }

  function paintScreens(list, titleText) {
    const wrap = document.getElementById("screenCards");
    if (!wrap) return;
    const titleEl = document.getElementById("screenResultsTitle");
    if (titleEl && titleText) titleEl.textContent = titleText;
    if (!list.length) {
      wrap.innerHTML = `<div class="scr-empty"><i class="fa-solid fa-magnifying-glass"></i><strong>${tr("مفيش اسكرينة للموديل ده", "No protector for this model")}</strong><span>${tr("جرّب اسم موديل تاني أو امسح الباركود", "Try another device name or scan the barcode")}</span></div>`;
      return;
    }
    SCR.lastList = list;
    wrap.innerHTML = list.map(screenCardHtml).join("");

    wrap.querySelectorAll("[data-scr-sell]").forEach(btn => {
      btn.addEventListener("click", () => {
        const id = Number(btn.getAttribute("data-scr-sell"));
        const slug = btn.getAttribute("data-type") || "";
        const item = list.find(x => x.id === id);
        if (!item) return;
        const variant = (item.types || []).find(t => t.type_slug === slug) || item;
        sellScreenVariant(item, variant);
      });
    });

    wrap.querySelectorAll("[data-scr-compat]").forEach(btn => {
      btn.addEventListener("click", () => {
        const id = Number(btn.getAttribute("data-scr-compat"));
        const box = document.getElementById(`scrCompat${id}`);
        const item = list.find(x => x.id === id);
        if (!box || !item) return;
        const open = box.style.display !== "none";
        if (open) {
          box.style.display = "none";
          btn.classList.remove("is-open");
          return;
        }
        if (!box.dataset.painted) {
          box.innerHTML = (item.models || []).map(m => `<span class="scr-compat-item">${esc(m.label)}</span>`).join("") +
            (Number(item.model_count || 0) > (item.models || []).length ? `<span class="scr-compat-more">+${Number(item.model_count) - (item.models || []).length}</span>` : "");
          box.dataset.painted = "1";
        }
        box.style.display = "grid";
        btn.classList.add("is-open");
      });
    });

    wrap.querySelectorAll("[data-scr-devices]").forEach(btn => {
      btn.addEventListener("click", () => openDevicesShell(Number(btn.getAttribute("data-scr-devices"))));
    });

    wrap.querySelectorAll("[data-scr-edit]").forEach(btn => {
      btn.addEventListener("click", () => openScreenForm(Number(btn.getAttribute("data-scr-edit"))));
    });
    // edit opens the card (size) with all its types, not a single protector
    wrap.querySelectorAll("[data-scr-edit-group]").forEach(btn => {
      btn.addEventListener("click", () => openScreenForm(Number(btn.getAttribute("data-scr-edit-group"))));
    });
  }

  function paintScreenStats(stats) {
    const map = { scrStatTotal: "cards", scrStatDevices: "devices", scrStatUnits: "units", scrStatMissing: "missing" };
    Object.entries(map).forEach(([id, key]) => {
      const el = document.getElementById(id);
      if (el && stats) el.textContent = String(Number(stats[key] || 0));
    });
    const missing = stats ? Number(stats.missing || 0) : 0;
    ["scrNavBadge", "scrNavBadgeStaff"].forEach(id => {
      const badge = document.getElementById(id);
      if (!badge) return;
      badge.textContent = String(missing);
      badge.style.display = missing > 0 ? "inline-block" : "none";
    });
  }

  function paintScrFilters() {
    const typeSel = document.getElementById("scrTypeFilter");
    if (typeSel && SCR.types.length) {
      const cur = SCR.type;
      typeSel.innerHTML = `<option value="">${tr("كل الأنواع", "All types")}</option>` +
        SCR.types.map(t => `<option value="${esc(t.slug)}">${esc(t.label)}</option>`).join("");
      typeSel.value = cur;
    }
    const brandSel = document.getElementById("scrBrandFilter");
    if (brandSel && SCR.brands.length) {
      // keep the current pick alive even when the list is rebuilt
      brandSel.innerHTML = `<option value="">${tr("كل الماركات", "All brands")}</option>` +
        SCR.brands.map(b => `<option value="${esc(b.brand)}">${esc(b.brand)} (${b.total})</option>`).join("");
      brandSel.value = SCR.brand;
    }
  }

  async function loadScreens(q, keepPage) {
    const params = new URLSearchParams();
    params.set("action", "list");
    if (SCR.missingOnly) params.set("missing", "1");
    if (SCR.brand) params.set("brand", SCR.brand);
    if (SCR.type) params.set("type", SCR.type);
    params.set("page", String(keepPage ? SCR.page : (SCR.page = 1)));
    params.set("per_page", String(SCR_PAGE_SIZE));
    SCR.lastQuery = q || "";
    try {
      const res = await apiFetch(`api/screens.php?${params.toString()}`);
      const list = res.screens || [];
      SCR.total = Number(res.total || list.length);
      if (res.types && res.types.length) SCR.types = res.types;
      paintScrFilters();
      paintScreens(list, SCR.missingOnly ? tr("الاسكرينات الناقصة", "Missing protectors") : tr("كل الاسكرينات", "All protectors"));
      paintScreenStats(res.stats || null);
      return list;
    } catch (err) {
      showToast(err.message, true);
      return [];
    }
  }

  /** free-text search: typos, Arabic spellings, "a 1 5", "c53" — all land on the same device */
  async function searchScreensFree(q) {
    const params = new URLSearchParams();
    params.set("action", "search");
    params.set("q", q);
    params.set("limit", "10");
    if (SCR.type) params.set("type", SCR.type);
    try {
      const res = await apiFetch(`api/screens.php?${params.toString()}`);
      const hits = res.hits || [];
      const list = res.screens || [];
      SCR.currentModel = res.model || null;
      const box = document.getElementById("screenSuggestions");
      if (box) {
        if (!hits.length) {
          box.innerHTML = `<span class="scr-model-none">${tr("مفيش جهاز بالاسم ده — جرّب اسم تاني أو امسح الباركود", "No device matches — try another spelling or scan the barcode")}</span>`;
        } else {
          box.innerHTML = hits.slice(0, 8).map((m, i) =>
            `<button type="button" class="scr-suggest${i === 0 ? " is-match" : " is-alt"}" data-model-id="${m.id}">${esc(m.label)}${(m.glass_numbers || []).length ? ` <b class="scr-suggest-no">#${(m.glass_numbers || []).join(" · #")}</b>` : ""}${m.screen_inch ? ` <em>${m.screen_inch}"</em>` : ""}${Number(m.id) === (res.model ? Number(res.model.id) : -1) ? ` <i class="fa-solid fa-check"></i>` : ""}</button>`
          ).join("");
          box.querySelectorAll("[data-model-id]").forEach(btn => {
            btn.addEventListener("click", () => {
              const id = Number(btn.getAttribute("data-model-id"));
              const input = document.getElementById("screenModelSearch");
              if (input) input.value = btn.textContent.trim().replace(/\s+\d+(\.\d+)?"\s*.*$/, "");
              searchScreensByModel("", id);
            });
          });
        }
      }
      if (!hits.length) {
        paintScreens([], tr("نتيجة البحث", "Search results"));
        return [];
      }
      // every hit that has glass in stock contributes its card, so nothing the user typed is hidden
      const found = list.length;
      const head = found === 0
        ? tr(`مفيش اسكرينة متسجلة لـ ${hits[0].label}`, `No protector stored for ${hits[0].label}`)
        : tr(`${hits[0].label} — ${found} زجاجة`, `${hits[0].label} — ${found} glass`);
      paintScreens(list, head);
      return list;
    } catch (err) {
      showToast(err.message, true);
      return [];
    }
  }

  async function searchScreensByModel(q, modelId) {
    const params = new URLSearchParams();
    params.set("action", "search_by_model");
    if (q) params.set("q", q);
    if (modelId) params.set("model_id", String(modelId));
    if (SCR.type) params.set("type", SCR.type);
    try {
      const res = await apiFetch(`api/screens.php?${params.toString()}`);
      const box = document.getElementById("screenSuggestions");
      const list = res.screens || [];
      SCR.currentModel = res.model || null;
      if (box) {
        if (!q && !modelId) {
          box.innerHTML = "";
        } else if (res.model) {
          const alts = (res.suggestions || []).slice(0, 6);
          box.innerHTML = `<span class="scr-model-pill"><i class="fa-solid fa-mobile-screen"></i> ${esc(res.model.label)}${res.model.screen_inch ? ` <em>${res.model.screen_inch}"</em>` : ""}</span>` +
            (alts.length ? `<span class="scr-suggest-sep">${tr("أو", "or")}</span>` + alts.map(m =>
              `<button type="button" class="scr-suggest is-alt" data-model-id="${m.id}">${esc(m.label)}</button>`
            ).join("") : "");
          box.querySelectorAll("[data-model-id]").forEach(btn => {
            btn.addEventListener("click", () => {
              const input = document.getElementById("screenModelSearch");
              if (input) input.value = btn.textContent.trim();
              searchScreensByModel("", Number(btn.getAttribute("data-model-id")));
            });
          });
        } else if ((res.suggestions || []).length) {
          box.innerHTML = (res.suggestions || []).slice(0, 8).map(m =>
            `<button type="button" class="scr-suggest" data-model-id="${m.id}">${esc(m.label)}${(m.glass_numbers || []).length ? ` <b class="scr-suggest-no">#${(m.glass_numbers || []).join(" · #")}</b>` : ""}${m.screen_inch ? ` <em>${m.screen_inch}"</em>` : ""}</button>`
          ).join("");
          box.querySelectorAll("[data-model-id]").forEach(btn => {
            btn.addEventListener("click", () => {
              const id = Number(btn.getAttribute("data-model-id"));
              const label = btn.textContent.trim();
              const input = document.getElementById("screenModelSearch");
              if (input) input.value = label;
              searchScreensByModel("", id);
            });
          });
        } else if (q) {
          box.innerHTML = `<span class="scr-model-none">${tr("مفيش موديل بالاسم ده — تقدر تضيفه من زر «الأجهزة»", "No device with this name — add it from the Devices button")}</span>`;
        } else {
          box.innerHTML = "";
        }
      }
      paintScreens(
        list,
        res.model ? tr(`اسكرينات تركب على ${res.model.label}`, `Protectors for ${res.model.label}`) : (q ? tr("نتيجة البحث", "Search results") : tr("كل الاسكرينات", "All protectors"))
      );
      return list;
    } catch (err) {
      showToast(err.message, true);
      return [];
    }
  }

  async function loadScreenSizes() {
    try {
      const res = await apiFetch("api/screens.php?action=list&per_page=60&tablets=1");
      SCR.sizes = (res.screens || []).map(s => ({
        id: s.id, width_mm: s.width_mm, height_mm: s.height_mm, type_slug: s.type_slug,
        size_label: s.size_label, model_count: s.model_count, first_model: s.first_model
      }));
      const sel = document.getElementById("scrPickSize");
      if (sel) {
        const map = new Map();
        SCR.sizes.forEach(s => {
          const key = `${s.width_mm}|${s.height_mm}`;
          const cur = map.get(key) || { width_mm: s.width_mm, height_mm: s.height_mm, label: s.size_label, types: [], models: s.model_count };
          cur.types.push(s.type_slug);
          cur.models = Math.max(cur.models, s.model_count);
          map.set(key, cur);
        });
        sel.innerHTML = [...map.values()].map(v =>
          `<option value="${v.width_mm}|${v.height_mm}" data-models="${v.models}">${esc(v.label)} — ${v.models} ${tr("جهاز", "devices")}</option>`
        ).join("");
        paintPickTypes();
      }
    } catch (_) {}
  }

  function paintPickTypes() {
    const box = document.getElementById("scrPickTypes");
    if (!box) return;
    box.innerHTML = SCR.types.map(t => `
      <label class="scr-type-check">
        <input type="checkbox" value="${esc(t.slug)}">
        <span>${esc(t.label)}</span>
      </label>`).join("");
    const info = document.getElementById("scrPickInfo");
    if (info) {
      const opt = document.getElementById("scrPickSize")?.selectedOptions?.[0];
      const models = opt ? Number(opt.getAttribute("data-models") || 0) : 0;
      info.value = models ? `${models} ${tr("جهاز على نفس المقاس", "devices on this size")}` : "—";
    }
  }

  async function loadScreensMeta() {
    try {
      const [typesRes, shelvesRes, brandsRes] = await Promise.all([
        apiFetch("api/screens.php?action=types"),
        apiFetch("api/screens.php?action=shelves"),
        apiFetch("api/screens.php?action=brands")
      ]);
      SCR.types = typesRes.types || [];
      SCR.shelves = shelvesRes.shelves || [];
      SCR.brands = (brandsRes.brands || []).slice().sort((a, b) => b.total - a.total);
      const shelfSelect = document.getElementById("scrShelf");
      if (shelfSelect) {
        shelfSelect.innerHTML = `<option value="">${tr("بدون رف", "No shelf")}</option>` +
          SCR.shelves.map(sh => `<option value="${esc(sh.shelf_code)}">${esc(sh.label)}</option>`).join("");
      }
      paintScrFilters();
    } catch (_) {}
  }

  function paintTypeChecks(preselect) {
    const box = document.getElementById("scrTypeChecks");
    if (!box) return;
    box.innerHTML = SCR.types.map(t => `
      <label class="scr-type-check">
        <input type="checkbox" value="${esc(t.slug)}" ${preselect && preselect.includes(t.slug) ? "checked" : ""}>
        <span>${esc(t.label)}</span>
      </label>`).join("");
  }

  function paintPriceHint() {
    const hint = document.getElementById("scrPriceHint");
    if (!hint) return;
    const w = Number(document.getElementById("scrWidth")?.value || 0);
    const h = Number(document.getElementById("scrHeight")?.value || 0);
    if (!w || !h) {
      hint.textContent = tr("اكتب المقاس وهتلاقي سعر كل نوع.", "Enter the size to preview each type price.");
      return;
    }
    const diag = Math.sqrt(w * w + h * h) / 25.4;
    // الأدمن بس هو اللي بيشوف أسعار الأنواع هنا
    const vals = IS_ADMIN
      ? SCR.types.map(t => `${t.label}: ${Number(t.sell_price) > 0 ? fmtMoney(t.sell_price) : "—"}`).join(" • ")
      : tr("الموظف بيشوف الرف بس", "employee sees the shelf only");
    hint.textContent = `${tr("المقاس", "Size")} ${diag.toFixed(2)}" — ${vals}`;
  }

  /* --------------------------------------------------- add / edit a size */
  function openScreenForm(id) {
    const shell = document.getElementById("screenFormShell");
    if (!shell) return;
    const form = document.getElementById("screenSaveForm");
    if (form) form.reset();
    document.getElementById("scrId").value = "0";
    document.getElementById("scrBarcode").value = "";
    document.getElementById("scrQty").value = "0";
    document.getElementById("scrLow").value = "3";
    document.getElementById("scrWidth").value = "";
    document.getElementById("scrHeight").value = "";
    const title = document.getElementById("screenFormTitle");
    if (title) title.textContent = tr("مقاس جديد", "New size");
    paintTypeChecks(SCR.type ? [SCR.type] : null);
    const pick = document.getElementById("scrPickShell");
    if (pick) {
      pick.style.display = id ? "none" : "block";
      if (!id) loadScreenSizes();
    }

    if (id) {
      const sc = SCR.lastList.find(x => x.id === id);
      if (!sc) return;
      // a card can hold several types: edit the first one, the size belongs to the whole card
      const firstType = (sc.types && sc.types.length) ? sc.types[0] : null;
      document.getElementById("scrId").value = String(sc.id);
      document.getElementById("scrBarcode").value = sc.barcode || (firstType ? firstType.barcode : "") || "";
      document.getElementById("scrWidth").value = sc.width_mm || (firstType ? firstType.width_mm : "") || "";
      document.getElementById("scrHeight").value = sc.height_mm || (firstType ? firstType.height_mm : "") || "";
      document.getElementById("scrShelf").value = sc.shelf_code || "";
      document.getElementById("scrDrawer").value = sc.drawer_label || "";
      document.getElementById("scrQty").value = String(sc.quantity ?? 0);
      document.getElementById("scrLow").value = String(sc.low_stock_threshold ?? 3);
      paintTypeChecks([sc.type_slug]);
      const checks = document.querySelectorAll("#scrTypeChecks input");
      checks.forEach(c => { c.disabled = true; });
      if (title) title.textContent = tr(`تعديل: ${scrTypeLabel(sc.type_slug)} ${scrSizeText(sc)}`, `Edit: ${scrTypeLabel(sc.type_slug)} ${scrSizeText(sc)}`);
    }
    paintPriceHint();
    renderScrChips();
    shell.style.display = "block";
    shell.scrollIntoView({ behavior: "smooth", block: "start" });
  }

  function renderScrChips() {
    const wrap = document.getElementById("scrModelChips");
    if (!wrap) return;
    const id = Number(document.getElementById("scrId")?.value || 0);
    if (!id) {
      wrap.innerHTML = "";
      return;
    }
    const sc = SCR.lastList.find(x => x.id === id);
    if (!sc) { wrap.innerHTML = ""; return; }
    const models = (sc.models || []).slice(0, 14);
    wrap.innerHTML = models.map(m => `<span class="scr-chip"><span>${esc(m.label)}</span></span>`).join("") +
      (Number(sc.model_count || 0) > models.length ? `<span class="scr-chip is-more">+${Number(sc.model_count) - models.length}</span>` : "");
  }

  /* ------------------------------------------- devices linked to a screen */
  async function openDevicesShell(screenId) {
    const shell = document.getElementById("screenDevicesShell");
    if (!shell) return;
    SCR.devicesFor = screenId;
    SCR.devicesGroup = screenId;
    const sc = SCR.lastList.find(x => x.id === screenId);
    const scTypes = (sc && sc.types) ? sc.types : [];
    const title = document.getElementById("screenDevicesTitle");
    if (title) {
      const typeNames = scTypes.length ? scTypes.map(t => t.type_label).join(" · ") : scrTypeLabel(sc ? sc.type_slug : "");
      title.innerHTML = `<i class="fa-solid fa-mobile-screen"></i> ${esc(typeNames)} · ${esc((sc && sc.size_label) || scrSizeText(sc || {}))} — ${tr("الأجهزة", "Devices")} <b>${sc ? sc.model_count : 0}</b>`;
    }
    // every type of the glass shares the same device list: link/unlink on all of them
    SCR.deviceForIds = scTypes.length ? scTypes.map(t => Number(t.id)) : [screenId];
    document.getElementById("scrDevSearch").value = "";
    document.getElementById("scrDevResults").innerHTML = "";
    paintDevChips(sc || null);
    shell.style.display = "block";
    shell.scrollIntoView({ behavior: "smooth", block: "start" });
  }

  function paintDevChips(screen) {
    const wrap = document.getElementById("scrDevChips");
    if (!wrap) return;
    const models = screen ? (screen.models || []) : [];
    const total = screen ? Number(screen.model_count || models.length) : 0;
    if (!models.length) {
      wrap.innerHTML = `<p class="scr-hint">${tr("مفيش أجهزة مربوطة بالاسكرينة دي", "No devices linked yet")}</p>`;
      return;
    }
    wrap.innerHTML = `
      <div class="scr-pick-head">${tr("مربوط", "Linked")}: <b>${total}</b> ${tr("جهاز", "devices")}</div>
      ${models.map(m => `
        <span class="scr-pick-item">
          <span>${esc(m.label)}</span>
          <button type="button" data-unlink="${m.id}" title="${tr("فصل", "Unlink")}"><i class="fa-solid fa-xmark"></i></button>
        </span>`).join("")}
      ${total > models.length ? `<span class="scr-pick-more">+${total - models.length} ${tr("جهاز كمان على نفس الاسكرينة", "more devices on this protector")}</span>` : ""}`;
    wrap.querySelectorAll("[data-unlink]").forEach(btn => {
      btn.addEventListener("click", async () => {
        try {
          const fd = new FormData();
          fd.set("action", "unlink_device");
          fd.set("id", String(SCR.devicesFor));
          fd.set("model_id", btn.getAttribute("data-unlink"));
          const res = await apiFetch("api/screens.php", { method: "POST", body: fd });
          showToast(res.message || tr("تم الفصل", "Unlinked"));
          await refreshLinkedScreen();
        } catch (err) {
          showToast(err.message, true);
        }
      });
    });
  }

  async function refreshLinkedScreen() {
    if (!SCR.devicesFor) return;
    try {
      const got = await apiFetch(`api/screens.php?action=get&id=${SCR.devicesFor}`);
      if (got.screen) {
        const sc = SCR.lastList.find(x => x.id === SCR.devicesFor);
        if (sc) Object.assign(sc, got.screen);
        paintDevChips(got.screen);
        loadScreens(SCR.lastQuery, true);
      }
    } catch (_) {}
  }

  async function searchDevicesToLink(q) {
    const box = document.getElementById("scrDevResults");
    if (!box) return;
    if (q.trim().length < 2) { box.innerHTML = ""; return; }
    try {
      const res = await apiFetch(`api/screens.php?action=models&q=${encodeURIComponent(q)}&limit=12`);
      const list = res.models || [];
      SCR.deviceModels = list;
      box.innerHTML = list.map(m => `
        <button type="button" class="scr-model-option" data-link-model="${m.id}">
          <i class="fa-solid fa-plus"></i> ${esc(m.label)}${m.screen_inch ? ` <em>${m.screen_inch}"</em>` : ""}
        </button>`).join("");
      box.querySelectorAll("[data-link-model]").forEach(btn => {
        btn.addEventListener("click", async () => {
          const mid = btn.getAttribute("data-link-model");
          try {
            const fd = new FormData();
            fd.set("action", "link_devices");
            fd.set("id", String(SCR.devicesFor));
            fd.set("model_ids", mid);
            const res = await apiFetch("api/screens.php", { method: "POST", body: fd });
            showToast(res.message || tr("تم الربط", "Linked"));
            await refreshLinkedScreen();
          } catch (err) {
            showToast(err.message, true);
          }
        });
      });
    } catch (_) {}
  }


  /* ==================== شاشة الاسكرينات: البحث بالرف + الأقسام الخمسة ==================== */
  const SCS = {
    sec: "locate",
    lastLocate: [],
    pickedId: 0,
    groupPicked: [],
    shelfTarget: null
  };

  /** الموظف بيكتب اسم الجهاز → إحنا بنقولّه الرف بس. مفيش أي سعر */
  async function paintLocateAnswer(q, modelId) {
    const box = document.getElementById("scrLocateAnswer");
    if (!box) return;
    if ((!q || q.trim().length < 2) && !modelId) {
      box.innerHTML = "";
      SCS.lastLocate = [];
      return;
    }
    try {
      const url = `api/screens.php?action=locate&q=${encodeURIComponent(q || "")}${modelId ? "&model_id=" + modelId : ""}`;
      const res = await apiFetch(url);
      const rows = res.results || [];
      SCS.lastLocate = rows;
      if (!rows.length) {
        box.innerHTML = `<div class="scr-locate is-none"><i class="fa-solid fa-circle-question"></i> ${tr("مفيش جهاز بالاسم ده — جرّب اسم تاني أو شوف القائمة", "No device by that name")}</div>`;
        return;
      }
      // الاسم اللي الأدمن دُسته/اختاره هو اللي بيتعرض — لو الجهاز ده له توافق مع جهاز تاني
      // الاسم برضه بيفضل هو، والتوافق بيتكتب تحته صغير
      box.innerHTML = rows.slice(0, 8).map(r => {
        const place = r.shelf
          ? `<b class="scr-locate-shelf">${esc(r.shelf)}</b>`
          : `<b class="scr-locate-shelf is-empty">${tr("الرف لسه مش متحدد", "No shelf set yet")}</b>`;
        const nums = (r.glass_numbers && r.glass_numbers.length) ? r.glass_numbers : (r.glass_no ? [r.glass_no] : []);
        const glass = nums.length
          ? `<span class="scr-locate-glass">${nums.map(n => "#" + Number(n)).join(" ")}</span>`
          : `<span class="scr-locate-glass is-none">${tr("ملوش رقم", "no number")}</span>`;
        const picked = Number(SCS.pickedId) === Number(r.id) ? " is-picked" : "";
        return `<div class="scr-locate${picked}" data-locate-id="${r.id}">
          <i class="fa-solid fa-location-dot"></i>
          <span class="scr-locate-name">${esc(r.label)}</span>${glass}
          <span class="scr-locate-sep">→</span>${place}
          <button type="button" class="btn btn-teal btn-sm" data-locate-pick="${r.id}">
            ${tr("اختار الاسم ده", "Use this name")}
          </button>
        </div>`;
      }).join("");
      box.querySelectorAll("[data-locate-pick]").forEach(btn => {
        btn.addEventListener("click", () => pickLocate(Number(btn.getAttribute("data-locate-pick"))));
      });
    } catch (_) {}
  }



  /** الأدمن اختار جهاز بالاسم: هو اللي بيتعرض، مهما كان مربوط بأنهي توافق */
  async function pickLocate(deviceId) {
    SCS.pickedId = deviceId;
    const row = (SCS.lastLocate || []).find(r => Number(r.id) === Number(deviceId));
    const input = document.getElementById("screenModelSearch");
    if (row && input) input.value = row.label;
    if (row) {
      const box = document.getElementById("scrLocateAnswer");
      const place = row.shelf
        ? `<b class="scr-locate-shelf">${esc(row.shelf)}</b>`
        : `<b class="scr-locate-shelf is-empty">${tr("الرف لسه مش متحدد", "No shelf set yet")}</b>`;
      if (box) {
        box.innerHTML = `<div class="scr-locate is-picked">
          <i class="fa-solid fa-location-dot"></i>
          <span class="scr-locate-name">${esc(row.label)}</span>
          ${(row.glass_numbers || []).map(n => `<span class="scr-locate-glass">#${Number(n)}</span>`).join(" ")}
          <span class="scr-locate-sep">→</span>${place}
          <span class="scr-locate-note">${tr("الاسم اللي انت اختارته هو اللي بيتعرض", "showing the name you picked")}</span>
        </div>`;
      }
      // الخانة اللي تحت بتتفتح على نفس الجهاز بالاسم اللي اختاره
      await paintLocateAnswer(row.label, deviceId);
    }
  }

  /* ============== مستعرض الأجهزة: كل ماركة لوحدها، وكل جهاز بصورته ============== */
  /* قد إيه كارت في الصفحة: الماركة صفّين، والبحث صف واحد ونص — والباقي صفحات */
  const BRAND_PER_PAGE = 12;
  const BRW = { brand: "", page: 1, q: "", brandList: [], devices: [], total: 0, pages: 1, search: "", searchPage: 1, searchPages: 1 };

  async function loadBrandList() {
    const box = document.getElementById("scrBrandMenu");
    try {
      const res = await apiFetch("api/screens.php?action=brands");
      BRW.brandList = res.brands || [];
      if (!BRW.brand) BRW.brand = BRW.brandList[0]?.brand || "";
      paintBrandList();
      const total = BRW.brandList.reduce((n, b) => n + (Number(b.total) || 0), 0);
      const count = document.getElementById("scrDevCount");
      if (count) count.textContent = tr(`${total} جهاز على ${BRW.brandList.length} ماركة`, `${total} devices across ${BRW.brandList.length} brands`);
      const sel = document.getElementById("scrDevBrand");
      if (sel) {
        const cur = sel.value;
        sel.innerHTML = `<option value="">${tr("اختار الماركة", "Pick the brand")}</option>` +
          BRW.brandList.map(b => `<option value="${esc(b.brand)}">${esc(b.brand)} (${b.total})</option>`).join("");
        if (cur) sel.value = cur;
      }
      if (!BRW.search) await loadBrandDevices(1);
    } catch (_) {
      if (box) box.innerHTML = "";
    }
  }

  /* الماركات بقت في قايمة صغيرة بتتفتح من الزرار اللي جمب البحث */
  function paintBrandList() {
    const box = document.getElementById("scrBrandMenu");
    const label = document.getElementById("scrBrandToggleLabel");
    if (label) {
      label.textContent = BRW.search
        ? tr("كل الماركات", "All brands")
        : (BRW.brand || tr("الماركات", "Brands"));
    }
    if (!box) return;
    const all = `<em>${BRW.brandList.reduce((n, b) => n + (Number(b.total) || 0), 0)}</em>`;
    box.innerHTML = BRW.brandList.map(b => `
      <button type="button" role="option" class="scr-brand-item${String(b.brand).toLowerCase() === String(BRW.brand).toLowerCase() ? " is-active" : ""}" data-brand="${esc(b.brand)}">
        <span>${esc(b.brand)}</span>
        <em>${b.total}</em>
      </button>`).join("") || `<span class="scr-brand-empty">${tr("مفيش ماركات", "No brands")}</span>`;
    box.querySelectorAll("[data-brand]").forEach(btn => {
      btn.addEventListener("click", async () => {
        BRW.brand = btn.getAttribute("data-brand");
        BRW.search = "";
        BRW.q = "";
        const search = document.getElementById("scrDeviceSearch");
        if (search) search.value = "";
        closeBrandMenu();
        paintBrandList();
        await loadBrandDevices(1);
      });
    });
    box.dataset.total = String(all);
  }

  function closeBrandMenu() {
    const picker = document.getElementById("scrBrandPicker");
    const toggle = document.getElementById("scrBrandToggle");
    if (picker) picker.classList.remove("is-open");
    if (toggle) toggle.setAttribute("aria-expanded", "false");
  }

  function openBrandMenu() {
    const picker = document.getElementById("scrBrandPicker");
    const toggle = document.getElementById("scrBrandToggle");
    if (picker) picker.classList.add("is-open");
    if (toggle) toggle.setAttribute("aria-expanded", "true");
    // الحالي يبان في القايمة
    const active = document.querySelector("#scrBrandMenu .scr-brand-item.is-active");
    if (active && typeof active.scrollIntoView === "function") active.scrollIntoView({ block: "nearest" });
  }

  /** قسم ماركة واحدة: كروت فيها الصورة والاسم، وصفحات */
  async function loadBrandDevices(page) {
    const list = document.getElementById("scrGroups");
    const head = document.getElementById("scrBrandHead");
    if (!list || !BRW.brand) return;
    BRW.page = page || 1;
    list.innerHTML = `<div class="scr-brand-loading"><i class="fa-solid fa-spinner fa-spin"></i></div>`;
    try {
      const params = new URLSearchParams({ action: "brand_devices", brand: BRW.brand, page: String(BRW.page), per_page: String(BRAND_PER_PAGE) });
      if (BRW.q) params.set("q", BRW.q);
      const res = await apiFetch(`api/screens.php?${params.toString()}`);
      BRW.devices = res.devices || [];
      BRW.total = res.total || 0;
      BRW.pages = res.pages || 1;
      if (head) {
        head.innerHTML = `<strong>${esc(BRW.brand)}</strong>
          <span>${BRW.total} ${tr("جهاز", "devices")} · ${BRW.page}/${BRW.pages}</span>`;
      }
      paintGroups(list, res.groups || [], BRW.devices);
      paintBrandPager();
    } catch (err) {
      list.innerHTML = `<p class="scr-hint">${esc(err.message)}</p>`;
    }
  }

  /** كارت جهاز: صورة + اسم + رقمه أو «لسه ملهاش مجموعة» */
  /* كارت بديل جوه المتصفح: صورة SVG فيها اسم الجهاز — بتتعرض لو الصورة مش موجودة */
  function devicePhDataUri(name, brand) {
    const esc2 = t => String(t || "").replace(/[&<>"']/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
    const title = String(name || brand || "?").slice(0, 28);
    const sub = brand && brand !== name ? String(brand).slice(0, 20) : "";
    const size = title.length > 20 ? 15 : (title.length > 14 ? 18 : 22);
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="240" height="240" viewBox="0 0 240 240">`
      + `<rect width="240" height="240" rx="18" fill="#f1f7f7"/>`
      + `<rect x="88" y="30" width="64" height="104" rx="10" fill="none" stroke="#a9c8cb" stroke-width="3"/>`
      + `<rect x="104" y="42" width="32" height="66" rx="4" fill="#d7e9ea"/>`
      + `<circle cx="120" cy="122" r="4" fill="#a9c8cb"/>`
      + `<text x="120" y="172" font-family="system-ui,Segoe UI,Roboto,sans-serif" font-size="${size}" font-weight="700" fill="#0f172a" text-anchor="middle">${esc2(title)}</text>`
      + (sub ? `<text x="120" y="196" font-family="system-ui,Segoe UI,Roboto,sans-serif" font-size="13" font-weight="600" fill="#64748b" text-anchor="middle">${esc2(sub)}</text>` : "")
      + `</svg>`;
    return "data:image/svg+xml;charset=utf-8," + encodeURIComponent(svg);
  }

  function deviceCard(d) {
    const glass = (d.glasses || [])[0];
    // الصورة بتيجي من image.php (كاش، ومن غير أي انتظار). لو مش متاحة لأي سبب،
    // بنعرض صورة بديلة فيها اسم الجهاز — مفيش مربع مكسور ومفيش ريلود.
    const ph = devicePhDataUri(d.model_name, d.brand);
    const shot = d.image
      ? `<span class="scr-dev-shot"><img class="scr-dev-img" src="${esc(d.image)}" alt="${esc(d.model_name)}" loading="lazy"
             data-src="${esc(d.image)}" data-ph="${esc(ph)}" data-tries="0"
             onerror="this.onerror=null;this.src=this.getAttribute('data-ph');"></span>`
      : `<span class="scr-dev-shot"><img class="scr-dev-img" src="${esc(ph)}" alt="${esc(d.model_name)}"></span>`;
    // الكارت: صورة + اسم + (تعديل / اختيار للدرج / مسح) — الدرج والعدد ليهم مكان واحد فوق
    return `<figure class="scr-dev-card${d.is_focus ? " is-focus" : ""}" data-dev="${d.id}" title="${esc((d.brand ? d.brand + ' ' : '') + d.model_name)}">
        ${shot}
        <figcaption>
          <strong>${esc(d.model_name)}</strong>
          <span class="scr-dev-actions">
            <button type="button" class="btn btn-ghost btn-sm" data-dev-edit="${d.id}" title="${tr("عدّل الاسم أو الصورة", "Edit name or photo")}">
              <i class="fa-solid fa-pen"></i> ${tr("تعديل", "Edit")}
            </button>
            <button type="button" class="btn btn-ghost btn-sm" data-dev-pick="${d.id}" title="${tr("اختاره للدرج اللي فوق", "Pick it for the drawer above")}">
              <i class="fa-solid fa-box-open"></i>
            </button>
            <button type="button" class="scr-dev-del" data-dev-del="${d.id}" title="${tr("امسح الجهاز نهائيًا", "Delete device permanently")}">
              <i class="fa-solid fa-xmark"></i>
            </button>
          </span>
        </figcaption>
      </figure>`;
  }

  /* الصور اللي طلعت بديلة (لسه بتتجهّز) بنجرّبها تاني في الخلفية — من غير أي ريلود */
  /*
   * بعد ما الصور تتنزّل على السيرفر (tools/prime_images.php) بنبدّلها بهدوء
   * من غير أي إعادة تحميل للصفحة. لو لسه، بنعرض البديل (اسم الجهاز) وبنحاول تاني
   * بعد شوية — مرتين بس، وبعد كده بنسيبها.
   */
  let devImgTimer = 0;
  function watchDeviceImages(root) {
    const box = root || document;
    window.clearTimeout(devImgTimer);
    devImgTimer = window.setTimeout(() => {
      const pending = [...box.querySelectorAll("img.scr-dev-img[data-src]")]
        .filter(img => Number(img.dataset.tries || 0) < 2);
      if (!pending.length) return;
      pending.slice(0, 40).forEach(img => {
        const tries = Number(img.dataset.tries || 0) + 1;
        img.dataset.tries = String(tries);
        const url = img.dataset.src;
        const probe = new Image();
        probe.onload = () => {
          img.onerror = null;
          img.src = url + (url.includes("?") ? "&" : "?") + "v=" + tries;
        };
        probe.src = url + (url.includes("?") ? "&" : "?") + "probe=" + tries;
      });
      if (pending.length) {
        watchDeviceImages(root);
      }
    }, 6000);
  }

  function paintBrandPager() {
    const bar = document.getElementById("scrBrandPager");
    if (!bar) return;
    if (BRW.pages <= 1) { bar.innerHTML = ""; return; }
    const page = BRW.page;
    const pages = BRW.pages;
    // أرقام الصفحات حوالين الصفحة الحالية
    const nums = new Set([1, pages, page, page - 1, page + 1, page - 2, page + 2]);
    const list = [...nums].filter(n => n >= 1 && n <= pages).sort((a, b) => a - b);
    let html = `<button type="button" class="btn btn-ghost btn-sm" data-page="${page - 1}" ${page <= 1 ? "disabled" : ""}>${tr("السابق", "Prev")}</button>`;
    let prev = 0;
    for (const n of list) {
      if (prev && n - prev > 1) html += `<span class="scr-pager-gap">…</span>`;
      html += `<button type="button" class="scr-pager-num${n === page ? " is-active" : ""}" data-page="${n}">${n}</button>`;
      prev = n;
    }
    html += `<button type="button" class="btn btn-ghost btn-sm" data-page="${page + 1}" ${page >= pages ? "disabled" : ""}>${tr("التالي", "Next")}</button>`;
    bar.innerHTML = html;
    bar.querySelectorAll("[data-page]").forEach(b => b.addEventListener("click", () => {
      const target = Number(b.getAttribute("data-page"));
      if (target >= 1 && target <= pages && target !== page) {
        loadBrandDevices(target);
        bar.scrollIntoView({ behavior: "smooth", block: "nearest" });
      }
    }));
  }

  /** بحث في كل الأجهزة (أي ماركة) — كروت بالصور وبرضه صفحات */
  /* البحث: نتيجة واحدة بس في الصف، والباقي في صفحات — مفيش سكرول طويل */
  const SEARCH_PER_PAGE = 12;

  async function searchAllDevices(q, page) {
    const list = document.getElementById("scrGroups");
    const head = document.getElementById("scrBrandHead");
    const bar = document.getElementById("scrBrandPager");
    if (!list) return;
    const term = (q || "").trim();
    if (term.length < 2) {
      BRW.search = "";
      BRW.searchPage = 1;
      if (head) head.innerHTML = "";
      if (bar) bar.innerHTML = "";
      await loadBrandDevices(1);
      return;
    }
    BRW.search = term;
    BRW.searchPage = Math.max(1, Number(page) || 1);
    list.innerHTML = `<div class="scr-brand-loading"><i class="fa-solid fa-spinner fa-spin"></i></div>`;
    try {
      const res = await apiFetch(`api/screens.php?action=device_search&per_page=${SEARCH_PER_PAGE}&page=${BRW.searchPage}&q=${encodeURIComponent(term)}`);
      const rows = res.devices || [];
      const total = Number(res.total) || 0;
      const pages = Math.max(1, Number(res.pages) || 1);
      BRW.searchPages = pages;
      if (head) {
        head.innerHTML = `<strong>${tr("نتيجة البحث", "Search results")}: ${esc(term)}</strong>
          <span>${total} ${tr("جهاز", "devices")} · ${BRW.searchPage}/${pages}</span>`;
      }
      // مجموعة الجهاز اللي بحثت عنه الأول (وهو أول واحد جواها)، وبعدها باقي النتايج
      const focus = res.focus && (res.focus.devices || []).length ? res.focus : null;
      if (focus) {
        // الجهاز اللي بحثت عنه أول واحد — مضمون مهما كان ترتيب السيرفر
        const first = rows[0] ? Number(rows[0].id) : 0;
        const fd = focus.devices;
        const at = fd.findIndex(x => Number(x.id) === first);
        if (at > 0) fd.unshift(fd.splice(at, 1)[0]);
        fd.forEach((x, i) => { x.is_focus = i === 0; });
      }
      const focusIds = focus ? new Set(focus.devices.map(d => Number(d.id))) : new Set();
      const rest = rows.filter(d => !focusIds.has(Number(d.id))).map(d => ({
        id: d.id, brand: d.brand, model_name: d.label, label: d.label,
        image: d.image, image_manual: d.image_manual, glasses: d.glasses || []
      }));
      let html = "";
      if (focus) {
        html += deviceGroupBlock({
          drawer: focus.drawer, quantity: focus.quantity, count: focus.count, devices: focus.devices
        }, { focus: true });
      }
      if (rest.length) {
        html += deviceGroupBlock({ drawer: "", quantity: 0, count: rest.length, devices: rest },
          { title: focus ? tr("نتايج تانية", "Other matches") : "" });
      }
      list.innerHTML = html || `<p class="scr-hint">${tr("مفيش جهاز بالاسم ده — جرّب جزء من الاسم", "Nothing by that name — try part of it")}</p>`;
      watchDeviceImages(list);
      bindDeviceCardButtons(list, [].concat(focus ? focus.devices : [], rest));
      paintSearchPager(pages);
    } catch (err) {
      list.innerHTML = `<p class="scr-hint">${esc(err.message)}</p>`;
    }
  }

  /* صفحات البحث: نفس شكل صفحات الماركة */
  function paintSearchPager(pages) {
    const bar = document.getElementById("scrBrandPager");
    if (!bar) return;
    const total = Math.max(1, Number(pages) || 1);
    const cur = Math.min(Math.max(1, BRW.searchPage || 1), total);
    if (total <= 1) { bar.innerHTML = ""; return; }
    const nums = [];
    const push = (n) => { if (!nums.includes(n)) nums.push(n); };
    push(1);
    for (let i = cur - 1; i <= cur + 1; i++) if (i > 1 && i < total) push(i);
    if (total > 1) push(total);
    nums.sort((a, b) => a - b);
    let html = `<button type="button" class="scr-pager-num" data-spage="${cur - 1}" ${cur === 1 ? "disabled" : ""}><i class="fa-solid fa-chevron-right"></i></button>`;
    let prev = 0;
    nums.forEach(n => {
      if (prev && n - prev > 1) html += `<span class="scr-pager-gap">…</span>`;
      html += `<button type="button" class="scr-pager-num${n === cur ? " is-active" : ""}" data-spage="${n}">${n}</button>`;
      prev = n;
    });
    html += `<button type="button" class="scr-pager-num" data-spage="${cur + 1}" ${cur === total ? "disabled" : ""}><i class="fa-solid fa-chevron-left"></i></button>`;
    bar.innerHTML = html;
    bar.querySelectorAll("[data-spage]").forEach(btn => {
      btn.addEventListener("click", () => {
        const n = Number(btn.getAttribute("data-spage"));
        if (!n || n === cur || n < 1 || n > total) return;
        searchAllDevices(BRW.search, n);
        const box = document.getElementById("scrGroups");
        if (box && typeof box.scrollIntoView === "function") box.scrollIntoView({ block: "nearest" });
      });
    });
  }

  /* ---------- المجموعات: كل درج = مجموعة، والدرج والعدد بيبانوا مرة واحدة بس ---------- */
  /**
   * بلوك مجموعة: هيدر فيه اسم الدرج + العدد، وتحته الهواتف بصورها بس.
   * المجموعة اللي جواها الجهاز اللي بحثت عنه بتاخد كلاس is-focus، والجهاز نفسه
   * بياخد is-focus كمان — وبيبقى أول واحد في المجموعة (الترتيب جاي من السيرفر).
   */
  function deviceGroupBlock(g, opts) {
    const o = opts || {};
    const hasDrawer = String(g.drawer || "").trim() !== "";
    const count = Number(g.count || (g.devices || []).length) || 0;
    const qty = Number(g.quantity) || 0;
    const head = o.title
      ? `<span class="scr-group-drawer"><i class="fa-solid fa-magnifying-glass"></i> ${esc(o.title)}</span>`
      : hasDrawer
      ? `<span class="scr-group-drawer"><i class="fa-solid fa-box-open"></i> ${esc(g.drawer)}${Number(g.parts) > 1 ? ` <em class="scr-group-part">(${Number(g.part)}/${Number(g.parts)})</em>` : ""}</span>
         <span class="scr-group-count"><i class="fa-solid fa-mobile-screen"></i> ${qty} ${tr("اسكرينة", "screens")}</span>`
      : `<span class="scr-group-drawer"><i class="fa-solid fa-box-open"></i> ${tr("من غير درج", "no drawer")}</span>`;
    return `<section class="scr-group${hasDrawer ? "" : " is-nodrawer"}${o.focus ? " is-focus" : ""}">
        <div class="scr-group-head">
          ${head}
          <span class="scr-group-devcount">${count} ${tr("جهاز", "devices")}</span>
        </div>
        <div class="scr-group-phones scr-device-grid">
          ${(g.devices || []).map(d => deviceCard(d)).join("")}
        </div>
      </section>`;
  }

  /** بعد أي تعديل في المجموعات: نعيد الصفحة الحالية من السيرفر (مصدر الحقيقة) */
  async function refreshScreensView() {
    if (BRW.search) await searchAllDevices(BRW.search, 1);
    else await loadBrandDevices(BRW.page || 1);
    loadBrandList().catch(() => {});
  }

  /** بيرسم المجموعات الجاية من السيرفر (مصدر الحقيقة الوحيد) وبيربط أزرارها */
  function paintGroups(container, groups, devices) {
    if (!container) return;
    const list = (groups || []).filter(g => (g.devices || []).length);
    if (!list.length) {
      container.innerHTML = `<p class="scr-hint">${tr("مفيش أجهزة هنا — ضيف جهاز من تحت.", "No devices here — add one below.")}</p>`;
      return;
    }
    container.innerHTML = list.map(g => deviceGroupBlock(g)).join("");
    watchDeviceImages(container);
    // بنربط على أجهزة المجموعات نفسها (فيها الاسم والصورة والدرج) مش على قائمة منفصلة
    const flat = [];
    list.forEach(g => (g.devices || []).forEach(d => flat.push(d)));
    (devices || []).forEach(d => { if (!flat.some(x => Number(x.id) === Number(d.id))) flat.push(d); });
    bindDeviceCardButtons(container, flat);
  }

  /** أزرار الكارت: تعديل / اختيار للدرج / مسح نهائي */
  function bindDeviceCardButtons(root, devices) {
    const box = root || document;
    const find = id => (devices || []).find(x => Number(x.id) === Number(id)) || { id: Number(id) };
    box.querySelectorAll("[data-dev-edit]").forEach(btn => {
      btn.addEventListener("click", () => {
        const dev = find(btn.getAttribute("data-dev-edit"));
        openDeviceEditor(dev);
      });
    });
    box.querySelectorAll("[data-dev-pick]").forEach(btn => {
      btn.addEventListener("click", () => {
        const dev = find(btn.getAttribute("data-dev-pick"));
        pickDrawerDevice(dev);
      });
    });
    box.querySelectorAll("[data-dev-del]").forEach(btn => {
      btn.addEventListener("click", () => {
        deleteDeviceForever(find(btn.getAttribute("data-dev-del")));
      });
    });
  }

  /* ---------- الدرج وعدد الاسكرينات: مكان واحد بس فوق القسم ---------- */
  const DRW = { device: null };

  /** يختار الجهاز من الكارت (📦) ويملا لوحة الدرج فوق */
  function pickDrawerDevice(dev) {
    if (!dev || !dev.id) return;
    DRW.device = dev;
    const bar = document.getElementById("scrDrawerBar");
    if (bar) {
      bar.classList.add("is-armed");
      if (typeof bar.scrollIntoView === "function") bar.scrollIntoView({ block: "nearest" });
    }
    const nameEl = document.getElementById("scrDrawerName");
    const qtyEl = document.getElementById("scrDrawerQty");
    const msg = document.getElementById("scrDrawerMsg");
    const g = (dev.glasses || [])[0] || {};
    if (nameEl) nameEl.value = String(g.drawer || dev.drawer || "");
    if (qtyEl) qtyEl.value = String(Number(g.quantity !== undefined && g.quantity !== null ? g.quantity : (dev.quantity || 0)) || 0);
    if (msg) msg.textContent = tr(`الدرج بيتسجل على «${dev.model_name || dev.label || ""}» — وكل هاتف بنفس الدرج هيبقى معاه في نفس المجموعة.`,
                                  `Saving for "${dev.model_name || dev.label || ""}" — every phone with the same drawer joins its group.`);
    paintDrawerPick();
    if (nameEl) { nameEl.focus(); nameEl.select(); }
  }

  /** شريحة الجهاز المختار جوه اللوحة */
  function paintDrawerPick() {
    const box = document.getElementById("scrDrawerPick");
    if (!box) return;
    if (!DRW.device) {
      box.innerHTML = `<span class="scr-drawerpick-chip is-empty"><i class="fa-solid fa-hand-pointer"></i> ${tr("اختار جهاز بالـ 📦", "Pick a phone with 📦")}</span>`;
      return;
    }
    const d = DRW.device;
    box.innerHTML = `<span class="scr-drawerpick-chip">
        <i class="fa-solid fa-mobile-screen"></i> ${esc(d.model_name || d.label || "")}
        <button type="button" data-pick-clear title="${tr("إلغاء الاختيار", "Clear")}"><i class="fa-solid fa-xmark"></i></button>
      </span>`;
    box.querySelector("[data-pick-clear]")?.addEventListener("click", () => {
      DRW.device = null;
      const msg = document.getElementById("scrDrawerMsg");
      if (msg) msg.textContent = tr("اختار الجهاز من الكروت بالـ 📦 الأول، بعدين اكتب الدرج والعدد.", "Pick a phone from the cards with 📦 first, then type the drawer and the count.");
      paintDrawerPick();
    });
  }

  /** حفظ واحد: الدرج + العدد على الجهاز المختار، وبعدين نعيد رسم المجموعات */
  async function saveDrawerPanel() {
    const btn = document.getElementById("scrDrawerSave");
    const msg = document.getElementById("scrDrawerMsg");
    if (!DRW.device || !DRW.device.id) {
      if (msg) msg.textContent = tr("اختار جهاز من الكروت الأول (زرار 📦).", "Pick a phone from the cards first (📦).");
      return;
    }
    const drawer = (document.getElementById("scrDrawerName")?.value || "").trim();
    const quantity = Math.max(0, Number(document.getElementById("scrDrawerQty")?.value || 0));
    if (btn) btn.disabled = true;
    try {
      const res = await apiFetch("api/screens.php?action=device_drawer", {
        method: "POST",
        json: { device_id: Number(DRW.device.id), drawer: drawer, quantity: quantity }
      });
      showToast(res.message || tr("الدرج اتسجل", "Drawer saved"));
      if (msg) msg.textContent = tr("اتحفظ ✔ — المجموعات اتحدّثت.", "Saved ✔ — groups refreshed.");
      // الجهاز المختار ياخد الدرج والعدد الجديد في الذاكرة كمان (لو ضغط حفظ تاني على طول)
      const g = { drawer: res.drawer || drawer, quantity: Number(res.quantity) || quantity, glass_no: res.glass_no };
      DRW.device = Object.assign({}, DRW.device, { glasses: [g], drawer: g.drawer, quantity: g.quantity });
      paintDrawerPick();
      const keepId = Number(DRW.device.id);
      await refreshScreensView();
      // بعد إعادة الرسم الكارت بقى نسخة جديدة — نختار منه تاني
      const again = (BRW.devices || []).find(x => Number(x.id) === keepId);
      if (again) DRW.device = again;
    } catch (err) {
      if (msg) msg.textContent = err.message;
    } finally {
      if (btn) btn.disabled = false;
    }
  }

  function initDrawerPanel() {
    const save = document.getElementById("scrDrawerSave");
    const qty = document.getElementById("scrDrawerQty");
    const nameEl = document.getElementById("scrDrawerName");
    if (save) save.addEventListener("click", saveDrawerPanel);
    [nameEl, qty].forEach(el => el && el.addEventListener("keydown", e => {
      if (e.key === "Enter") { e.preventDefault(); saveDrawerPanel(); }
    }));
    paintDrawerPick();
  }

  /**
   * تعديل جهاز: الاسم، الماركة، أو صورة بلينك (جوجل درايف/أي لينك).
   * مفيش رفع ملفات — الأدمن بيحطّ لينك وخلاص، ومفيش مساحة بتتاكل على السيرفر.
   */
  function openDeviceEditor(dev) {
    const id = Number(dev && dev.id);
    if (!id) return;
    closeDeviceEditor();
    const brands = (BRW.brandList || []).map(b => b.brand);
    if (dev.brand && !brands.some(b => String(b).toLowerCase() === String(dev.brand).toLowerCase())) {
      brands.unshift(dev.brand);
    }
    const wrap = document.createElement("div");
    wrap.className = "scr-modal-back";
    wrap.id = "scrDeviceEditor";
    wrap.innerHTML = `
      <div class="scr-modal" role="dialog" aria-modal="true">
        <div class="scr-modal-head">
          <strong><i class="fa-solid fa-pen"></i> ${tr("تعديل الجهاز", "Edit device")}</strong>
          <button type="button" class="scr-modal-x" data-ed-close><i class="fa-solid fa-xmark"></i></button>
        </div>
        <div class="scr-modal-body">
          <div class="scr-ed-preview">
            <img id="scrEdPreview" src="${esc(dev.image || "")}" alt="">
            <span>${tr("معاينة الصورة", "Photo preview")}</span>
          </div>
          <label class="scr-ed-field">
            <span>${tr("الماركة", "Brand")}</span>
            <select id="scrEdBrand" class="form-control">
              ${brands.map(b => `<option value="${esc(b)}"${String(b).toLowerCase() === String(dev.brand || "").toLowerCase() ? " selected" : ""}>${esc(b)}</option>`).join("")}
            </select>
          </label>
          <label class="scr-ed-field">
            <span>${tr("اسم الموديل", "Model name")}</span>
            <input type="text" id="scrEdModel" class="form-control" value="${esc(dev.model_name || "")}">
          </label>
          <label class="scr-ed-field">
            <span>${tr("لينك الصورة (اختياري)", "Photo link (optional)")}</span>
            <input type="url" id="scrEdImage" class="form-control" dir="ltr" placeholder="https://…" value="${esc(dev.image_manual || "")}">
            <small class="scr-hint">${tr("حطّ لينك صورة من جوجل أو درايف مباشرة — مفيش رفع ملفات، فمفيش مساحة بتتاكل. سيبها فاضية عشان ترجع صورة الجهاز الأصلية.", "Paste a direct photo link — no uploads, so no server space is used. Leave empty to go back to the device's original photo.")}</small>
          </label>
          <p class="scr-hint" id="scrEdMsg"></p>
        </div>
        <div class="scr-modal-foot">
          <button type="button" class="btn btn-ghost" data-ed-close>${tr("إلغاء", "Cancel")}</button>
          <button type="button" class="btn btn-teal" id="scrEdSave"><i class="fa-solid fa-floppy-disk"></i> ${tr("حفظ", "Save")}</button>
        </div>
      </div>`;
    document.body.appendChild(wrap);
    wrap.querySelectorAll("[data-ed-close]").forEach(b => b.addEventListener("click", closeDeviceEditor));
    wrap.addEventListener("click", (e) => { if (e.target === wrap) closeDeviceEditor(); });

    const img = wrap.querySelector("#scrEdPreview");
    const link = wrap.querySelector("#scrEdImage");
    link.addEventListener("input", () => {
      const v = link.value.trim();
      img.src = v || dev.image || "";
    });
    img.addEventListener("error", () => {
      img.src = devicePhDataUri(dev.model_name, dev.brand);
    });

    wrap.querySelector("#scrEdSave").addEventListener("click", async () => {
      const btn = wrap.querySelector("#scrEdSave");
      const msg = wrap.querySelector("#scrEdMsg");
      const brand = wrap.querySelector("#scrEdBrand").value.trim();
      const model = wrap.querySelector("#scrEdModel").value.trim();
      const image = link.value.trim();
      if (!brand || !model) {
        msg.textContent = tr("الماركة والاسم مطلوبين.", "Brand and name are required.");
        return;
      }
      btn.disabled = true;
      try {
        const res = await apiFetch("api/screens.php?action=save_device", {
          method: "POST",
          json: { id, brand, model_name: model, image_url: image }
        });
        const saved = res.device || {};
        // نحدّث الكارت في مكانه — مفيش إعادة تحميل
        const card = document.querySelector(`.scr-dev-card[data-dev="${id}"]`);
        if (card) {
          const strong = card.querySelector("figcaption strong");
          if (strong) strong.textContent = saved.model_name || model;
          const pic = card.querySelector("img.scr-dev-img");
          if (pic && saved.image) {
            pic.dataset.src = saved.image;
            pic.dataset.ph = devicePhDataUri(saved.model_name || model, saved.brand || brand);
            pic.onerror = function () { this.onerror = null; this.src = this.getAttribute("data-ph"); };
            pic.removeAttribute("data-done");
            pic.dataset.tries = "0";
            pic.src = saved.image;
          }
          card.setAttribute("title", `${saved.brand || brand} ${saved.model_name || model}`);
        }
        const inList = (BRW.devices || []).find(x => Number(x.id) === id);
        if (inList) {
          inList.brand = saved.brand || brand;
          inList.model_name = saved.model_name || model;
          if (saved.image) inList.image = saved.image;
        }
        closeDeviceEditor();
        showToast(res.message || tr("الجهاز اتعدّل", "Device updated"));
      } catch (err) {
        msg.textContent = err.message;
      } finally {
        btn.disabled = false;
      }
    });
    const first = wrap.querySelector("#scrEdModel");
    if (first) { first.focus(); first.select(); }
  }

  function closeDeviceEditor() {
    document.getElementById("scrDeviceEditor")?.remove();
  }

  /**
   * مسح جهاز نهائيًا: بنسأل الأول «متأكد؟» (مع اسم الجهاز)، ولو قال آه
   * بنمسحه من الداتابيز بكل حاجة بتاعته — والكارت بيختفي من غير ريلود.
   */
  async function deleteDeviceForever(dev) {
    const id = Number(dev && dev.id);
    if (!id) return;
    const name = [dev.brand, dev.model_name].filter(Boolean).join(" ") || tr("الجهاز", "device");
    if (!confirm(tr(`متأكد إنك تمسح «${name}» نهائيًا من الداتابيز؟\nهيتشال هو ورقم زجاجته وكل الروابط بتاعته، ومش هيرجع تاني.`,
                    `Permanently delete "${name}" from the database?\nIts glass number and all links go with it, and it will not come back.`))) {
      return;
    }
    try {
      const res = await apiFetch(`api/screens.php?action=delete_device`, {
        method: "POST",
        json: { id: id, confirm: "1" }
      });
      // نشيل الكارت من الشاشة على طول
      document.querySelectorAll(`[data-dev-del="${id}"]`).forEach(b => b.closest(".scr-dev-card")?.remove());
      BRW.devices = (BRW.devices || []).filter(x => Number(x.id) !== id);
      if (typeof BRW.total === "number" && BRW.total > 0) BRW.total -= 1;
      const head = document.getElementById("scrBrandHead");
      if (head) {
        const strong = head.querySelector("strong");
        const label = strong ? strong.innerHTML : esc(BRW.brand || "");
        head.innerHTML = `<strong>${label}</strong><span>${BRW.total} ${tr("جهاز", "devices")} · ${tr("صفحة", "page")} ${BRW.page}/${BRW.pages}</span>`;
      }
      showToast(res.message || tr("اتمسح نهائيًا", "Deleted for good"));
      if (DRW.device && Number(DRW.device.id) === id) {
        DRW.device = null;
        paintDrawerPick();
      }
      // المجموعات بتترتب من جديد (المجموعة اللي فضيت بتختفي)
      await refreshScreensView();
    } catch (err) {
      showToast(err.message, true);
    }
  }

  function paintBrandOptions() {
    loadBrandList().catch(() => {});
  }

  /* ---------- ١ إضافة جهاز ---------- */
  async function searchDevicesForGroup(q, boxId, onPick) {
    const box = document.getElementById(boxId);
    if (!box) return;
    if (!q || q.trim().length < 2) { box.innerHTML = ""; return; }
    try {
      const res = await apiFetch(`api/screens.php?action=models&q=${encodeURIComponent(q)}&limit=12`);
      const list = res.models || [];
      box.innerHTML = list.map(m => `
        <button type="button" class="scr-model-option" data-pick="${m.id}">
          <i class="fa-solid fa-plus"></i> ${esc(m.label)}
          ${(m.glass_numbers || []).length ? `<em>#${(m.glass_numbers || []).join(" · #")}</em>` : ""}
        </button>`).join("") || `<span class="scr-model-none">${tr("مفيش نتيجة", "No match")}</span>`;
      box.querySelectorAll("[data-pick]").forEach(btn => btn.addEventListener("click", () => {
        const m = list.find(x => String(x.id) === btn.getAttribute("data-pick"));
        if (m) onPick(m);
        box.innerHTML = "";
      }));
    } catch (_) {}
  }

  function paintPickedChips(boxId, list, onChange) {
    const wrap = document.getElementById(boxId);
    if (!wrap) return;
    wrap.innerHTML = list.map((d, i) => `
      <span class="scr-pick-item"><span>${esc(d.label)}</span>
        <button type="button" data-drop="${i}"><i class="fa-solid fa-xmark"></i></button></span>`).join("");
    wrap.querySelectorAll("[data-drop]").forEach(b => b.addEventListener("click", () => {
      list.splice(Number(b.getAttribute("data-drop")), 1);
      paintPickedChips(boxId, list, onChange);
      onChange && onChange();
    }));
  }

  const DEV_LINKS = [];   // الأجهزة اللي هتاخد نفس اسكرينة الجهاز الجديد

  async function submitAddDevice(e) {
    e.preventDefault();
    let brand = document.getElementById("scrDevBrand").value.trim();
    const model = document.getElementById("scrDevModel").value.trim();
    if (brand === "__new") {
      const typed = (window.prompt(tr("اسم الماركة الجديدة؟", "New brand name?"), "") || "").trim();
      if (!typed) return;
      brand = typed;
      const sel = document.getElementById("scrDevBrand");
      if (sel) {
        const opt = document.createElement("option");
        opt.value = typed;
        opt.textContent = typed;
        sel.insertBefore(opt, sel.lastElementChild);
        sel.value = typed;
      }
    }
    if (!brand || !model) {
      showToast(tr("اختار الماركة واكتب اسم الموديل", "Pick the brand and type the model"), true);
      return;
    }
    const fd = new FormData();
    fd.set("action", "save_model");
    fd.set("brand", brand);
    fd.set("model_name", model);
    fd.set("device_kind", document.getElementById("scrDevKind")?.value || "phone");
    // لينك صورة (اختياري) — من غير رفع ملفات
    const imgLink = (document.getElementById("scrDevImage")?.value || "").trim();
    if (imgLink) fd.set("image_url", imgLink);
    // «نفس اسكرينة» = نفس رقم الزجاجة
    const same = DEV_LINKS[0] || null;
    if (same) fd.set("link_to", String(same.id));
    try {
      const res = await apiFetch("api/screens.php", { method: "POST", body: fd });
      const newId = Number(res.id || 0);
      // الشريك لسه ملوش رقم زجاجة؟ بنعمل رقم ونحط الاتنين عليه — من غير أي قياس
      if (same && newId && !(same.glass_numbers || []).length) {
        const g = new FormData();
        g.set("action", "assign_glass");
        g.set("glass_no", "0");
        g.append("device_ids[]", String(same.id));
        g.append("device_ids[]", String(newId));
        await apiFetch("api/screens.php", { method: "POST", body: g });
      }
      showToast(res.message || tr("تمت إضافة الجهاز", "Device added"));
      document.getElementById("scrDevModel").value = "";
      const imgEl = document.getElementById("scrDevImage");
      if (imgEl) imgEl.value = "";
      DEV_LINKS.length = 0;
      paintPickedChips("scrDevLinkChips", DEV_LINKS);
      await loadScreensMeta();
      // الجهاز الجديد يظهر على طول في ماركته، ولو أخد رقم جديد يبان في لوحة الرفوف
      BRW.brand = brand;
      await loadBrandList();
      await loadBrandDevices(1);
      await loadStockBoard();
      paintDeviceCount();
    } catch (err) {
      showToast(err.message, true);
    }
  }

  async function paintDeviceCount() {
    const el = document.getElementById("scrDevCount");
    if (!el) return;
    try {
      const res = await apiFetch("api/screens.php?action=list&per_page=1");
      const st = res.stats || {};
      const brandCount = (BRW.brandList || []).length || (SCR.brands || []).length;
      el.textContent = tr(`الكتالوج فيه ${st.devices || 0} جهاز من ${brandCount} ماركة — مش لازم تكتب جهاز موجود، اكتب اللي بتستخدمه.`,
        `${st.devices || 0} devices in the catalog across ${brandCount} brands.`);
    } catch (_) {}
  }






  /* ---------- ٥ الناقص + التصدير ---------- */
  async function loadMissingList(all) {
    const box = document.getElementById("scrMissingList");
    if (!box) return;
    try {
      const res = await apiFetch("api/screens.php?action=missing_report&all=1");
      const rows = res.rows || [];
      const count = document.getElementById("scrMissingCount");
      if (count) count.textContent = tr(`${rows.length} رقم`, `${rows.length} numbers`);
      // الناقص = رقم عدده صفر
      const missing = rows.filter(r => Number(r.quantity) <= 0);
      box.innerHTML = missing.length
        ? `<table class="scr-table">
            <thead><tr><th>${tr("الرقم", "#")}</th><th>${tr("الاسم", "Name")}</th><th>${tr("الرف", "Shelf")}</th></tr></thead>
            <tbody>${missing.map(r => `<tr>
              <td>#${Number(r.glass_no)}</td>
              <td>${esc(r.main_device || "")}</td>
              <td>${esc(r.shelf || "—")}</td>
            </tr>`).join("")}</tbody></table>`
        : `<p class="scr-hint">${tr("كل الأرقام فيها عدد — مفيش ناقص", "Every number has stock — nothing missing")}</p>`;
      // رابط الاكسل جاي جاهز من السيرفر بمساره الصح (بياخد كل الأرقام)
      const link = document.getElementById("btnExportMissing");
      if (link && !link.getAttribute("href")) link.href = apiUrl("api/screens.php?action=export_missing");
    } catch (_) {}
  }

  /* ================= لوحة الرفوف: كل رقم في سطر — الرف + العدد الإجمالي، خلاص ================= */
  const BRD = { rows: [], shelves: [], solo: [], soloTotal: 0, q: "", shown: 80, soloShown: 30, soloQ: "" };

  async function loadStockBoard() {
    const box = document.getElementById("scrBoard");
    if (!box) return;
    box.innerHTML = `<div class="scr-brand-loading"><i class="fa-solid fa-spinner fa-spin"></i></div>`;
    try {
      const res = await apiFetch(`api/screens.php?action=stock_board${BRD.q ? "&q=" + encodeURIComponent(BRD.q) : ""}`);
      BRD.rows = res.rows || [];
      BRD.shelves = res.shelves || [];
      BRD.solo = res.solo || [];
      BRD.soloTotal = res.solo_total || 0;
      paintStockBoard();
      paintSoloList();
    } catch (err) {
      box.innerHTML = `<p class="scr-hint">${esc(err.message)}</p>`;
    }
  }

  function paintStockBoard() {
    const box = document.getElementById("scrBoard");
    const head = document.getElementById("scrBoardHead");
    if (head) {
      head.innerHTML = `
        <span class="scr-th scr-th-shelf">${tr("الرف", "Shelf")}</span>
        <span class="scr-th scr-th-no">${tr("الرقم", "#")}</span>
        <span class="scr-th scr-th-dev">${tr("الاسم والأجهزة", "Name & devices")}</span>
        <span class="scr-th scr-th-qty">${tr("العدد", "Qty")}</span>
        <span class="scr-th scr-th-save"></span>`;
    }
    const head2 = document.getElementById("scrBoardHead2");
    if (head2) {
      head2.innerHTML = `
        <span class="scr-th scr-th-shelf">${tr("الرف", "Shelf")}</span>
        <span class="scr-th scr-th-no"></span>
        <span class="scr-th scr-th-dev">${tr("الاسم", "Name")}</span>
        <span class="scr-th scr-th-qty">${tr("العدد", "Qty")}</span>
        <span class="scr-th scr-th-save"></span>`;
    }
    const toolbar = document.getElementById("scrBoardToolbar");
    if (toolbar) {
      const empty = BRD.rows.filter(r => !r.shelf_code).length;
      const units = BRD.rows.reduce((sum, r) => sum + (Number(r.quantity) || 0), 0);
      const firstShelf = BRD.shelves[0] || "";
      toolbar.innerHTML = `
        <span class="scr-hint">${BRD.rows.length} ${tr("مجموعة", "groups")} · ${units} ${tr("اسكرينة", "screens")}${empty ? ` · ${empty} ${tr("من غير رف", "no shelf")}` : ""}</span>
        ${empty && firstShelf ? `<button type="button" class="btn btn-ghost btn-sm" id="btnFillShelves">
            <i class="fa-solid fa-wand-magic-sparkles"></i> ${tr("اللي من غير رف خليه " + firstShelf, "Put the shelf-less on " + firstShelf)}
          </button>` : ""}`;
      document.getElementById("btnFillShelves")?.addEventListener("click", fillEmptyShelves);
    }
    if (!box) return;
    const rows = BRD.rows.slice(0, BRD.shown);
    if (!rows.length) {
      box.innerHTML = `<p class="scr-hint">${tr("مفيش أرقام لسه — ضيف اسم جهاز تحت وهو بياخد رقم لوحده.", "No numbers yet — add a device name below and it gets its own number.")}</p>`;
      const more0 = document.getElementById("scrBoardMore");
      if (more0) more0.innerHTML = "";
      return;
    }
    box.innerHTML = rows.map(r => `<div class="scr-row${r.shelf_code ? "" : " is-noshelf"}" data-row="${r.glass_no}">
        <div class="scr-td scr-td-shelf">
          <input type="text" class="form-control scr-shelf-input" list="scrShelfOptions"
                 data-shelf-row="${r.glass_no}" value="${esc(r.shelf_code || "")}" placeholder="${tr("رف", "shelf")}">
        </div>
        <div class="scr-td scr-td-no">#${r.glass_no}</div>
        <div class="scr-td scr-td-dev">
          <strong>${esc(r.glass_label || "")}</strong>
          <span>${r.device_count > 1
            ? `${r.device_count} ${tr("أجهزة على نفس الاسكرينة", "devices share this screen")}`
            : tr("لوحده — مفيش توافقات", "on its own")}</span>
        </div>
        <div class="scr-td scr-td-qty">
          <input type="number" min="0" step="1" inputmode="numeric" class="form-control scr-qty-input"
                 data-row-qty="${r.glass_no}" value="${Number(r.quantity) || 0}">
        </div>
        <div class="scr-td scr-td-save">
          <button type="button" class="btn btn-teal btn-sm" data-row-save="${r.glass_no}">
            <i class="fa-solid fa-floppy-disk"></i>
          </button>
        </div>
      </div>`).join("") + `<datalist id="scrShelfOptions">${BRD.shelves.map(sc => `<option value="${esc(sc)}">`).join("")}</datalist>`;

    box.querySelectorAll("[data-row-save]").forEach(btn => {
      btn.addEventListener("click", () => saveBoardRow(Number(btn.getAttribute("data-row-save"))));
    });
    const more = document.getElementById("scrBoardMore");
    if (more) {
      more.innerHTML = BRD.rows.length > BRD.shown
        ? `<button type="button" class="btn btn-ghost btn-sm" id="btnBoardMore">${tr("اعرض أكتر", "Show more")} (${BRD.rows.length - BRD.shown})</button>`
        : "";
      document.getElementById("btnBoardMore")?.addEventListener("click", () => { BRD.shown += 80; paintStockBoard(); });
    }
  }

  /* الأسماء اللي ملهاش مجموعة: كل واحد سطر لوحده برفّه وعدده */
  function paintSoloList() {
    const box = document.getElementById("scrSoloList");
    if (!box) return;
    const count = document.getElementById("scrSoloCount");
    if (count) count.textContent = `${BRD.soloTotal} ${tr("جهاز", "devices")}`;
    const all = (BRD.solo || []).filter(d => !BRD.soloQ || String(d.label).toLowerCase().includes(BRD.soloQ.toLowerCase()));
    const rows = all.slice(0, BRD.soloShown);
    if (!rows.length) {
      box.innerHTML = `<p class="scr-hint">${tr("كل الأسماء دخلت مجموعات — مفيش حاجة هنا", "Every name is in a group — nothing here")}</p>`;
      return;
    }
    box.innerHTML = rows.map(d => `<div class="scr-row is-solo" data-solo-row="${d.device_id}">
        <div class="scr-td scr-td-shelf">
          <input type="text" class="form-control scr-shelf-input" list="scrShelfOptions2"
                 data-solo-shelf="${d.device_id}" placeholder="${tr("رف", "shelf")}">
        </div>
        <div class="scr-td scr-td-no"><i class="fa-solid fa-user"></i></div>
        <div class="scr-td scr-td-dev">
          <strong>${esc(d.label)}</strong>
          <span>${tr("لوحده — مفيش توافقات", "on its own — no compatibility")}</span>
        </div>
        <div class="scr-td scr-td-qty">
          <input type="number" min="0" step="1" inputmode="numeric" class="form-control scr-qty-input"
                 data-solo-qty="${d.device_id}" value="0">
        </div>
        <div class="scr-td scr-td-save">
          <button type="button" class="btn btn-teal btn-sm" data-solo-save="${d.device_id}">
            <i class="fa-solid fa-plus"></i>
          </button>
        </div>
      </div>`).join("") + `<datalist id="scrShelfOptions2">${BRD.shelves.map(sc => `<option value="${esc(sc)}">`).join("")}</datalist>`;
    box.querySelectorAll("[data-solo-save]").forEach(btn => {
      btn.addEventListener("click", () => saveSoloRow(Number(btn.getAttribute("data-solo-save"))));
    });
    const more = document.getElementById("scrSoloMore");
    if (more) {
      more.innerHTML = all.length > BRD.soloShown
        ? `<button type="button" class="btn btn-ghost btn-sm" id="btnSoloMore">${tr("اعرض أكتر", "Show more")} (${all.length - BRD.soloShown})</button>`
        : "";
      document.getElementById("btnSoloMore")?.addEventListener("click", () => { BRD.soloShown += 30; paintSoloList(); });
    }
  }

  /** جهاز لوحده: بياخد رقم ومجموعة لوحده، ورفّه وعدده من نفس السطر */
  async function saveSoloRow(deviceId) {
    const fd = new FormData();
    fd.set("action", "assign_glass");
    fd.set("glass_no", "0");
    fd.set("shelf_code", (document.querySelector(`[data-solo-shelf="${deviceId}"]`)?.value || "").trim());
    fd.set("quantity", (document.querySelector(`[data-solo-qty="${deviceId}"]`)?.value || "0").trim() || "0");
    fd.append("device_ids[]", String(deviceId));
    try {
      const res = await apiFetch("api/screens.php", { method: "POST", body: fd });
      showToast(res.message || tr("بقى مجموعة لوحده", "Now its own group"));
      await loadStockBoard();
    } catch (err) {
      showToast(err.message, true);
    }
  }

  /** اللي من غير رف: بياخدوا أول رف موجود في اللوحة — بزر واحد */
  async function fillEmptyShelves() {
    const shelf = (BRD.shelves || [])[0] || "";
    if (!shelf) {
      showToast(tr("اكتب رف في خانة أي سطر الأول", "Type a shelf in any row first"), true);
      return;
    }
    const jobs = BRD.rows.filter(r => !r.shelf_code).map(r => {
      const fd = new FormData();
      fd.set("action", "set_shelf");
      fd.set("glass_no", String(r.glass_no));
      fd.set("shelf_code", shelf);
      return apiFetch("api/screens.php", { method: "POST", body: fd });
    });
    try {
      await Promise.all(jobs);
      showToast(tr(`${jobs.length} رقم على رف ${shelf}`, `${jobs.length} numbers on shelf ${shelf}`));
      await loadStockBoard();
    } catch (err) {
      showToast(err.message, true);
    }
  }

  /** حفظ سطر واحد: الرف + العدد الإجمالي */
  async function saveBoardRow(no) {
    const row = BRD.rows.find(r => Number(r.glass_no) === Number(no));
    if (!row) return;
    const jobs = [];
    const wantQty = Math.max(0, Number(document.querySelector(`[data-row-qty="${no}"]`)?.value || 0));
    if (Number.isFinite(wantQty) && wantQty !== Number(row.quantity)) {
      const fd = new FormData();
      fd.set("action", "set_qty");
      fd.set("glass_no", String(no));
      fd.set("quantity", String(wantQty));
      jobs.push(apiFetch("api/screens.php", { method: "POST", body: fd }));
    }
    const shelf = (document.querySelector(`[data-shelf-row="${no}"]`)?.value || "").trim();
    if (shelf !== (row.shelf_code || "")) {
      const fd = new FormData();
      fd.set("action", "set_shelf");
      fd.set("glass_no", String(no));
      fd.set("shelf_code", shelf);
      fd.set("drawer_label", row.drawer_label || "");
      jobs.push(apiFetch("api/screens.php", { method: "POST", body: fd }));
    }
    if (!jobs.length) {
      showToast(tr("مفيش حاجة اتغيرت", "Nothing changed"));
      return;
    }
    try {
      await Promise.all(jobs);
      showToast(tr(`#${no} اتحفظ`, `#${no} saved`));
      await loadStockBoard();
    } catch (err) {
      showToast(err.message, true);
    }
  }

  function initScreenSections() {
    /* لوحة الرفوف: بحث + تحميل */
    let brdTimer = 0;
    document.getElementById("scrBoardSearch")?.addEventListener("input", e => {
      window.clearTimeout(brdTimer);
      const q = e.currentTarget.value.trim();
      brdTimer = window.setTimeout(() => { BRD.q = q; BRD.shown = 60; loadStockBoard(); }, 220);
    });
    document.getElementById("btnBoardRefresh")?.addEventListener("click", () => loadStockBoard());
    let soloTimer = 0;
    let devTimer = 0;
    document.getElementById("scrBrandToggle")?.addEventListener("click", (e) => {
      e.stopPropagation();
      const picker = document.getElementById("scrBrandPicker");
      if (picker && picker.classList.contains("is-open")) closeBrandMenu();
      else openBrandMenu();
    });
    // أي ضغطة برّه القايمة بتقفلها
    document.addEventListener("click", (e) => {
      const picker = document.getElementById("scrBrandPicker");
      if (!picker || !picker.classList.contains("is-open")) return;
      if (!picker.contains(e.target)) closeBrandMenu();
    });
    document.addEventListener("keydown", (e) => { if (e.key === "Escape") closeBrandMenu(); });

    document.getElementById("scrDeviceSearch")?.addEventListener("input", e => {
      window.clearTimeout(devTimer);
      const q = e.currentTarget.value.trim();
      devTimer = window.setTimeout(() => searchAllDevices(q, 1), 220);
    });
    document.getElementById("btnDeviceSearchClear")?.addEventListener("click", () => {
      const inp = document.getElementById("scrDeviceSearch");
      if (inp) inp.value = "";
      searchAllDevices("", 1);
    });
    // لوحة الرفوف/الأسماء/الناقص اتشالت من القسم — الأجهزة بس هي اللي فاضلة

    /* مستعرض الأجهزة: الماركات على الشريط + أول ماركة مفتوحة */
    paintBrandOptions();
    /* الدرج وعدد الاسكرينات: مكان واحد بس — الشريط اللي فوق المجموعات */
    initDrawerPanel();

    /* تجهيز الصور في الخلفية مرة واحدة كل فتحة — مش بيستنّى ومش بيعطّل أي حاجة.
       لو السيرفر مش مسموح له بالاتصال الخارجي، بيفضل يرجّع بسرعة وخلاص. */
    try {
      fetch(apiUrl("tools/prime_images.php?limit=40&seconds=8"), { method: "GET", credentials: "same-origin" })
        .then(r => r.text())
        .catch(() => {});
    } catch (_) {}

    /* ١ إضافة جهاز */
    document.getElementById("scrAddDeviceForm")?.addEventListener("submit", submitAddDevice);

    let brTimer = 0;
    document.getElementById("scrBrandDeviceSearch")?.addEventListener("input", e => {
      window.clearTimeout(brTimer);
      const q = e.currentTarget.value.trim();
      brTimer = window.setTimeout(() => { BRW.q = q; loadBrandDevices(1); }, 220);
    });
    let dlTimer = 0;
    document.getElementById("scrDevLinkSearch")?.addEventListener("input", e => {
      window.clearTimeout(dlTimer);
      const q = e.currentTarget.value.trim();
      dlTimer = window.setTimeout(() => searchDevicesForGroup(q, "scrDevLinkResults", m => {
        if (DEV_LINKS.some(x => x.id === m.id)) return;
        DEV_LINKS.push(m);
        paintPickedChips("scrDevLinkChips", DEV_LINKS);
      }), 200);
    });

    paintDeviceCount();
  }


  let screensInited = false;
  function bootScreens() {
    if (screensInited) return;
    screensInited = true;
    initScreensTab();
  }

  /* ============================ أرقام الزجاج (glass numbers) ============================ */
  const GLS = {
    list: [],
    q: "",
    editing: 0,          // the number being edited (0 = a new one)
    devices: [],         // phones chosen for the number being edited
    results: []
  };

  function glassSizeText(g) {
    if (!g || !g.width_mm || !g.height_mm) return "";
    const w = Number(g.width_mm).toFixed(1).replace(/\.0$/, "");
    const h = Number(g.height_mm).toFixed(1).replace(/\.0$/, "");
    return `${w} × ${h} mm`;
  }

  function glassRowHtml(g) {
    const examples = (g.examples || []).map(x => esc(x)).join(" · ");
    const more = Number(g.device_count || 0) > (g.examples || []).length
      ? ` <em>+${Number(g.device_count) - (g.examples || []).length}</em>` : "";
    // الموظف بيشوف الرف مش السعر
    const place = g.shelf ? esc(g.shelf) : tr("بدون رف", "no shelf");
    const size = glassSizeText(g);
    return `
      <div class="scr-glass-row" data-glass-no="${g.glass_no}">
        <div class="scr-glass-no"><span>#</span>${g.glass_no}</div>
        <div class="scr-glass-body">
          <strong class="scr-glass-label">${esc(g.label || "")}${size ? ` <em>· ${size}</em>` : ""}</strong>
          <span class="scr-glass-phones">${examples ? examples + more : `<i>${tr("مفيش موبايلات لسه", "no phones yet")}</i>`}</span>
        </div>
        <div class="scr-glass-meta">
          <span class="scr-glass-count"><i class="fa-solid fa-mobile-screen"></i> ${Number(g.device_count || 0)}</span>
          <span class="scr-glass-shelf"><i class="fa-solid fa-location-dot"></i> ${place}</span>
        </div>
        ${IS_ADMIN ? `<button type="button" class="btn btn-ghost btn-sm" data-glass-edit="${g.glass_no}"><i class="fa-solid fa-pen"></i></button>` : ""}
      </div>`;
  }

  function paintGlassList() {
    const wrap = document.getElementById("scrGlassList");
    if (!wrap) return;
    if (!GLS.list.length) {
      wrap.innerHTML = `<div class="scr-empty"><i class="fa-solid fa-list-ol"></i><strong>${tr("مفيش أرقام مطابقة", "No numbers match")}</strong><span>${tr("جرّب رقم تاني أو اسم موبايل", "Try another number or a phone name")}</span></div>`;
      return;
    }
    wrap.innerHTML = GLS.list.map(glassRowHtml).join("");
    wrap.querySelectorAll("[data-glass-edit]").forEach(btn => {
      btn.addEventListener("click", () => openGlassForm(Number(btn.getAttribute("data-glass-edit"))));
    });
  }

  async function loadGlasses(q) {
    if (typeof q === "string") GLS.q = q;
    const params = new URLSearchParams({ action: "glasses" });
    if (GLS.q) params.set("q", GLS.q);
    try {
      const res = await apiFetch(`api/screens.php?${params.toString()}`);
      GLS.list = res.glasses || [];
      paintGlassList();
      return GLS.list;
    } catch (err) {
      showToast(err.message, true);
      return [];
    }
  }

  function paintGlassDeviceChips() {
    const wrap = document.getElementById("glassDeviceChips");
    if (!wrap) return;
    wrap.innerHTML = GLS.devices.map(d =>
      `<button type="button" class="scr-chip" data-glass-remove="${d.id}" title="${tr("شيل من الرقم", "Remove from number")}">
         ${esc(d.label || `${d.brand} ${d.model_name}`)} <i class="fa-solid fa-xmark"></i>
       </button>`).join("");
    wrap.querySelectorAll("[data-glass-remove]").forEach(btn => {
      btn.addEventListener("click", () => {
        const id = Number(btn.getAttribute("data-glass-remove"));
        GLS.devices = GLS.devices.filter(d => Number(d.id) !== id);
        paintGlassDeviceChips();
      });
    });
  }

  async function searchDevicesForGlass(q) {
    const box = document.getElementById("glassDeviceResults");
    if (!box) return;
    const term = String(q || "").trim();
    if (term.length < 2) {
      box.innerHTML = "";
      return;
    }
    try {
      const res = await apiFetch(`api/screens.php?action=models&q=${encodeURIComponent(term)}&limit=10`);
      const list = (res.models || []).filter(m => !GLS.devices.some(d => Number(d.id) === Number(m.id)));
      GLS.results = list;
      if (!list.length) {
        box.innerHTML = `<span class="scr-model-none">${tr("مفيش موبايل بالاسم ده — تقدر تضيفه كجهاز جديد من شاشة الأجهزة", "No phone matches — you can add it as a new device from the devices screen")}</span>`;
        return;
      }
      box.innerHTML = list.map((m, i) => `
        <button type="button" class="scr-model-result${i === 0 ? " is-match" : ""}" data-glass-add="${m.id}">
          <i class="fa-solid fa-mobile-screen"></i>
          <span class="scr-model-name">${esc(m.label)}</span>
          ${(m.glass_numbers || []).length ? `<span class="scr-model-nums">#${(m.glass_numbers || []).join(" · #")}</span>` : ""}
          ${m.screen_inch ? `<em>${m.screen_inch}"</em>` : ""}
        </button>`).join("");
      box.querySelectorAll("[data-glass-add]").forEach(btn => {
        btn.addEventListener("click", () => {
          const id = Number(btn.getAttribute("data-glass-add"));
          const m = GLS.results.find(x => Number(x.id) === id);
          if (!m) return;
          if (!GLS.devices.some(d => Number(d.id) === id)) {
            GLS.devices.push({ id, brand: m.brand, model_name: m.model_name, label: m.label });
          }
          const input = document.getElementById("glassDeviceSearch");
          if (input) input.value = "";
          box.innerHTML = "";
          paintGlassDeviceChips();
          paintGlassKnownHint(m);
        });
      });
    } catch (err) {
      showToast(err.message, true);
    }
  }

  /** shows the numbers this phone already has, so nobody numbers the same glass twice */
  function paintGlassKnownHint(model) {
    const hint = document.getElementById("glassKnownHint");
    if (!hint) return;
    const nums = (model && model.glass_numbers) || [];
    hint.innerHTML = nums.length
      ? `<i class="fa-solid fa-circle-check"></i> ${tr("الموبايل ده على زجاجة رقم", "This phone is already on glass")} <strong>#${nums.join(" · #")}</strong> — ${tr("لو حفظت هيتضاف للرقم الجديد كمان", "saving adds the new number too")}`
      : "";
  }

  function openGlassForm(no) {
    const shell = document.getElementById("glassFormShell");
    if (!shell) return;
    GLS.editing = Number(no || 0);
    GLS.devices = [];
    const title = document.getElementById("glassFormTitle");
    const numLabel = document.getElementById("glassNoLabel");
    const label = document.getElementById("glassLabel");
    const del = document.getElementById("btnDeleteGlass");
    const search = document.getElementById("glassDeviceSearch");
    const results = document.getElementById("glassDeviceResults");
    const hint = document.getElementById("glassKnownHint");
    if (results) results.innerHTML = "";
    if (hint) hint.innerHTML = "";
    if (search) search.value = "";
    if (GLS.editing > 0) {
      const g = GLS.list.find(x => Number(x.glass_no) === GLS.editing) || {};
      if (title) title.textContent = tr(`رقم الزجاجة #${GLS.editing}`, `Glass #${GLS.editing}`);
      if (numLabel) numLabel.value = `#${GLS.editing}`;
      if (label) label.value = g.label || "";
      if (del) del.style.display = "";
      // load the phones already on this number
      apiFetch(`api/screens.php?action=glass&no=${GLS.editing}`).then(res => {
        const g2 = res.glass || {};
        GLS.devices = (g2.devices || []).map(d => ({ id: d.id, brand: d.brand, model_name: d.model_name, label: d.label }));
        paintGlassDeviceChips();
      }).catch(() => paintGlassDeviceChips());
    } else {
      if (title) title.textContent = tr("رقم زجاجة جديد", "New glass number");
      if (numLabel) numLabel.value = tr("هياخد الرقم اللي بعده", "takes the next number");
      if (label) label.value = "";
      if (del) del.style.display = "none";
      paintGlassDeviceChips();
    }
    shell.style.display = "block";
    shell.scrollIntoView({ behavior: "smooth", block: "start" });
    setTimeout(() => label?.focus(), 200);
  }

  async function saveGlass() {
    const label = (document.getElementById("glassLabel")?.value || "").trim();
    if (!label) {
      showToast(tr("اكتب اسم الزجاجة الأول", "Give the glass a name first"), true);
      return;
    }
    const fd = new FormData();
    fd.set("action", "save_glass");
    fd.set("glass_no", String(GLS.editing || 0));
    fd.set("label", label);
    GLS.devices.forEach(d => fd.append("device_ids[]", String(d.id)));
    try {
      const res = await apiFetch("api/screens.php", { method: "POST", body: fd });
      showToast(res.message || tr("تم الحفظ", "Saved"));
      // attach the chips (a new number is known only after the save)
      if (GLS.devices.length && res.glass && Number(res.glass_no) > 0) {
        const fd2 = new FormData();
        fd2.set("action", "assign_glass");
        fd2.set("glass_no", String(res.glass_no));
        GLS.devices.forEach(d => fd2.append("device_ids[]", String(d.id)));
        try { await apiFetch("api/screens.php", { method: "POST", body: fd2 }); } catch (_) {}
      }
      const shell = document.getElementById("glassFormShell");
      if (shell) shell.style.display = "none";
      await loadGlasses();
    } catch (err) {
      showToast(err.message, true);
    }
  }

  async function deleteGlass() {
    if (!GLS.editing) return;
    if (!window.confirm(tr(`تحذف رقم ${GLS.editing}؟ الموبايلات هتفضل في القايمة بس من غير الرقم ده.`, `Delete number ${GLS.editing}? The phones stay in the list, without this number.`))) return;
    const fd = new FormData();
    fd.set("action", "delete_glass");
    fd.set("glass_no", String(GLS.editing));
    try {
      await apiFetch("api/screens.php", { method: "POST", body: fd });
      showToast(tr("الرقم اتشال", "Number removed"));
      const shell = document.getElementById("glassFormShell");
      if (shell) shell.style.display = "none";
      await loadGlasses();
    } catch (err) {
      showToast(err.message, true);
    }
  }

  function initGlassNumbers() {
    document.querySelectorAll("[data-scr-view]").forEach(btn => {
      btn.addEventListener("click", () => {
        const view = btn.getAttribute("data-scr-view");
        document.querySelectorAll("[data-scr-view]").forEach(b => b.classList.toggle("is-active", b === btn));
        const cards = document.getElementById("scrViewCards");
        const nums = document.getElementById("scrViewNumbers");
        if (cards) cards.style.display = view === "cards" ? "" : "none";
        if (nums) nums.style.display = view === "numbers" ? "" : "none";
        if (view === "numbers") loadGlasses();
      });
    });
    const search = document.getElementById("scrGlassSearch");
    let timer = 0;
    search?.addEventListener("input", () => {
      window.clearTimeout(timer);
      const q = search.value.trim();
      timer = window.setTimeout(() => loadGlasses(q), 220);
    });
    document.getElementById("btnNewGlass")?.addEventListener("click", () => openGlassForm(0));
    const devSearch = document.getElementById("glassDeviceSearch");
    let devTimer = 0;
    devSearch?.addEventListener("input", () => {
      window.clearTimeout(devTimer);
      const q = devSearch.value.trim();
      devTimer = window.setTimeout(() => searchDevicesForGlass(q), 200);
    });
    document.getElementById("btnSaveGlass")?.addEventListener("click", saveGlass);
    document.getElementById("btnDeleteGlass")?.addEventListener("click", deleteGlass);
    document.querySelectorAll("[data-close-shell]").forEach(btn => {
      if (btn.getAttribute("data-close-shell") !== "glassFormShell") return;
      btn.addEventListener("click", () => {
        const el = document.getElementById("glassFormShell");
        if (el) el.style.display = "none";
      });
    });
  }

  function initScreensTab() {
    const search = document.getElementById("screenModelSearch");
    let timer = 0;
    if (search) {
      search.addEventListener("input", () => {
        SCR.currentModel = null;
        window.clearTimeout(timer);
        const q = search.value.trim();
        SCS.pickedId = 0;
        paintLocateAnswer(q);           // الرف على طول
        timer = window.setTimeout(() => {
          if (q.length >= 1) searchScreensFree(q);
          else {
            const box = document.getElementById("screenSuggestions");
            if (box) box.innerHTML = "";
            loadScreens("");
          }
        }, 200);
      });
      search.addEventListener("keydown", e => {
        if (e.key !== "Enter") return;
        e.preventDefault();
        const q = search.value.trim();
        if (/^[A-Za-z]{2,5}-?[A-Za-z0-9]{1,6}$/.test(q)) {
          apiFetch(`api/screens.php?action=lookup&code=${encodeURIComponent(q.toUpperCase())}`)
            .then(res => {
              if (res.found) {
                playScanBeep();
                paintScreens([res.screen], tr("نتيجة المسح", "Scanned protector"));
                const box = document.getElementById("screenSuggestions");
                if (box) box.innerHTML = `<span class="scr-model-pill is-code"><i class="fa-solid fa-barcode"></i> ${esc(q)}</span>`;
                return;
              }
              searchScreensFree(q);
            })
            .catch(() => searchScreensFree(q));
          return;
        }
        searchScreensFree(q);
      });
    }
    document.getElementById("btnScreenSearchClear")?.addEventListener("click", () => {
      if (search) search.value = "";
      SCR.currentModel = null;
      const box = document.getElementById("screenSuggestions");
      if (box) box.innerHTML = "";
      loadScreens("");
    });
    document.getElementById("btnToggleMissing")?.addEventListener("click", e => {
      SCR.missingOnly = !SCR.missingOnly;
      SCR.page = 1;
      e.currentTarget.classList.toggle("is-on", SCR.missingOnly);
      loadScreens(search ? search.value.trim() : "");
    });
    document.getElementById("scrBrandFilter")?.addEventListener("change", e => {
      SCR.brand = e.currentTarget.value;
      SCR.page = 1;
      loadScreens(search ? search.value.trim() : "");
    });
    document.getElementById("scrTypeFilter")?.addEventListener("change", e => {
      SCR.type = e.currentTarget.value;
      SCR.page = 1;
      const q = search ? search.value.trim() : "";
      if (q) searchScreensByModel(q);
      else loadScreens("");
    });
    document.getElementById("btnNewScreen")?.addEventListener("click", () => openScreenForm(0));
    initGlassNumbers();
    initScreenSections();
    loadMissingList(true);
    document.querySelectorAll("[data-close-shell]").forEach(btn => {
      btn.addEventListener("click", () => {
        const el = document.getElementById(btn.getAttribute("data-close-shell"));
        if (el) el.style.display = "none";
      });
    });
    document.getElementById("scrWidth")?.addEventListener("input", paintPriceHint);
    document.getElementById("scrHeight")?.addEventListener("input", paintPriceHint);
    document.getElementById("scrDevSearch")?.addEventListener("input", e => searchDevicesToLink(e.currentTarget.value));

    document.getElementById("scrPickSize")?.addEventListener("change", paintPickTypes);
    document.getElementById("btnPickTypes")?.addEventListener("click", async () => {
      const val = document.getElementById("scrPickSize")?.value || "";
      if (!val) return;
      const [w, h] = val.split("|");
      const picked = [...document.querySelectorAll("#scrPickTypes input:checked")].map(c => c.value);
      if (!picked.length) {
        showToast(tr("اختار نوع واحد على الأقل", "Pick at least one type"), true);
        return;
      }
      try {
        const fd = new FormData();
        fd.set("action", "add_existing_size");
        fd.set("width_mm", w);
        fd.set("height_mm", h);
        fd.set("types", picked.join(","));
        const res = await apiFetch("api/screens.php", { method: "POST", body: fd });
        showToast(res.message || tr("تمت الإضافة", "Added"));
        const shell = document.getElementById("screenFormShell");
        if (shell) shell.style.display = "none";
        await loadScreensMeta();
        loadScreens(SCR.lastQuery, true);
      } catch (err) {
        showToast(err.message, true);
      }
    });

    // فورم الأنواع القديم اتشال من الشاشة — التعديل بقى في لوحة الرف والعدد
    if (false) document.getElementById("screenTypeForm")?.addEventListener("submit", async e => {
      e.preventDefault();
      const fd = new FormData();
      fd.set("action", "save_type");
      fd.set("slug", document.getElementById("scrTypeSlug").value || "");
      // الاسم اللي الأدمن كتبه هو اللي بيتحفظ — العربي أو الإنجليزي، مش لازم الاتنين
      const arName = document.getElementById("scrTypeAr").value.trim();
      const enName = document.getElementById("scrTypeEn").value.trim();
      fd.set("name_ar", arName || enName);
      fd.set("name_en", enName || arName);
      fd.set("sell_price", document.getElementById("scrTypeSell").value || "0");
      fd.set("cost_price", document.getElementById("scrTypeCost").value || "0");
      fd.set("min_sell_price", document.getElementById("scrTypeMin").value || "0");
      try {
        const res = await apiFetch("api/screens.php", { method: "POST", body: fd });
        showToast(res.message || tr("تم الحفظ", "Saved"));
        await loadScreensMeta();
        loadScreens(SCR.lastQuery, true);
      } catch (err) {
        showToast(err.message, true);
      }
    });

    document.getElementById("screenSaveForm")?.addEventListener("submit", async e => {
      e.preventDefault();
      const id = Number(document.getElementById("scrId").value || 0);
      const width = document.getElementById("scrWidth").value;
      const height = document.getElementById("scrHeight").value;
      const picked = [...document.querySelectorAll("#scrTypeChecks input:checked")].map(c => c.value);
      try {
        if (id > 0) {
          const fd = new FormData();
          fd.set("action", "save");
          fd.set("id", String(id));
          fd.set("barcode", document.getElementById("scrBarcode").value);
          fd.set("type_slug", picked[0] || "");
          fd.set("width_mm", width);
          fd.set("height_mm", height);
          fd.set("shelf_code", document.getElementById("scrShelf").value);
          fd.set("drawer_label", document.getElementById("scrDrawer").value);
          fd.set("quantity", document.getElementById("scrQty").value || "0");
          fd.set("low_stock_threshold", document.getElementById("scrLow").value || "3");
          const res = await apiFetch("api/screens.php", { method: "POST", body: fd });
          showToast(res.message || tr("تم الحفظ", "Saved"));
        } else {
          if (!picked.length) {
            showToast(tr("اختار نوع واحد على الأقل", "Pick at least one type"), true);
            return;
          }
          const fd = new FormData();
          fd.set("action", "save_size");
          fd.set("width_mm", width);
          fd.set("height_mm", height);
          fd.set("types", picked.join(","));
          const res = await apiFetch("api/screens.php", { method: "POST", body: fd });
          showToast(res.message || tr("تم الإنشاء", "Created"));
        }
        const shell = document.getElementById("screenFormShell");
        if (shell) shell.style.display = "none";
        loadScreens(SCR.lastQuery, true);
      } catch (err) {
        showToast(err.message, true);
      }
    });

    /* pick the existing device the new phone shares its glass with */
    let sameTimer = 0;
    document.getElementById("scrNewSameSearch")?.addEventListener("input", e => {
      const q = e.currentTarget.value.trim();
      const box = document.getElementById("scrNewSameResults");
      document.getElementById("scrNewSameId").value = "";
      if (e.currentTarget.dataset.picked) {
        delete e.currentTarget.dataset.picked;
        const picked = document.getElementById("scrNewSamePicked");
        if (picked) picked.textContent = tr("اختار جهاز والجهاز الجديد هياخد نفس قايمة الاسكرينات بتاعته — من غير أي قياس.", "Pick a device and the new phone inherits its protector list — no measuring needed.");
      }
      window.clearTimeout(sameTimer);
      if (q.length < 2) { if (box) box.innerHTML = ""; return; }
      sameTimer = window.setTimeout(async () => {
        try {
          const res = await apiFetch(`api/screens.php?action=models&q=${encodeURIComponent(q)}&limit=10`);
          const list = res.models || [];
          if (!box) return;
          box.innerHTML = list.length
            ? list.map(m => `<button type="button" class="scr-model-option" data-same-model="${m.id}"><i class="fa-solid fa-link"></i> ${esc(m.label)}${m.screen_inch ? ` <em>${m.screen_inch}"</em>` : ""}</button>`).join("")
            : `<p class="scr-hint">${tr("مفيش جهاز بالاسم ده — علّم على «مفيش جهاز شبهه».", "No device found — tick “nothing matches”.")}</p>`;
          box.querySelectorAll("[data-same-model]").forEach(btn => {
            btn.addEventListener("click", () => {
              const id = btn.getAttribute("data-same-model");
              document.getElementById("scrNewSameId").value = id;
              const input = document.getElementById("scrNewSameSearch");
              input.value = btn.textContent.trim();
              input.dataset.picked = "1";
              box.innerHTML = "";
              const picked = document.getElementById("scrNewSamePicked");
              if (picked) picked.textContent = tr(`هياخد نفس اسكرينات: ${input.value}`, `Will inherit the protectors of: ${input.value}`);
              const standalone = document.getElementById("scrNewStandalone");
              if (standalone) standalone.checked = false;
            });
          });
        } catch (_) {}
      }, 240);
    });

    // "اختيار من الأرقام": quick numbers right inside the add-device form
    document.getElementById("btnNewGlassPick")?.addEventListener("click", async () => {
      const box = document.getElementById("scrGlassQuick");
      if (!box) return;
      if (box.dataset.open === "1") {
        box.dataset.open = "0";
        box.innerHTML = "";
        return;
      }
      box.dataset.open = "1";
      box.innerHTML = `<span class="scr-model-none">${tr("بيحمّل الأرقام…", "loading numbers…")}</span>`;
      try {
        const res = await apiFetch("api/screens.php?action=glasses");
        const list = res.glasses || [];
        box.innerHTML = list.slice(0, 40).map(g =>
          `<button type="button" class="scr-chip" data-glass-pick="${g.glass_no}">
             <b>#${g.glass_no}</b> ${esc((g.label || "").slice(0, 22))}
           </button>`).join("") || `<span class="scr-model-none">${tr("مفيش أرقام لسه", "no numbers yet")}</span>`;
        box.querySelectorAll("[data-glass-pick]").forEach(btn => {
          btn.addEventListener("click", () => {
            const input = document.getElementById("scrNewGlassNo");
            if (input) input.value = btn.getAttribute("data-glass-pick");
            box.dataset.open = "0";
            box.innerHTML = "";
            showToast(tr(`هيتضاف على زجاجة رقم ${btn.getAttribute("data-glass-pick")}`, `will join glass #${btn.getAttribute("data-glass-pick")}`));
          });
        });
      } catch (err) {
        showToast(err.message, true);
      }
    });

    document.getElementById("btnCreateModel")?.addEventListener("click", async () => {
      const brand = document.getElementById("scrNewBrand").value.trim();
      const model = document.getElementById("scrNewModel").value.trim();
      const sameId = document.getElementById("scrNewSameId")?.value || "";
      const standalone = !!document.getElementById("scrNewStandalone")?.checked;
      if (!brand || !model) {
        showToast(tr("اكتب الماركة والموديل", "Enter brand and model"), true);
        return;
      }
      if (!sameId && !standalone) {
        showToast(tr("اختار الجهاز اللي شبهه، أو علّم على «مفيش جهاز شبهه».", "Pick a similar device, or tick “nothing matches”."), true);
        return;
      }
      try {
        const fd = new FormData();
        fd.set("action", "save_model");
        fd.set("brand", brand);
        fd.set("model_name", model);
        if (sameId) fd.set("link_to", sameId);
        else if (SCR.devicesFor) fd.set("link_screen", String(SCR.devicesFor));
        const glassNo = (document.getElementById("scrNewGlassNo")?.value || "").trim();
        if (glassNo) fd.set("glass_no", glassNo);
        const res = await apiFetch("api/screens.php", { method: "POST", body: fd });
        showToast(res.message || tr("تمت إضافة الجهاز", "Device added"));
        document.getElementById("scrNewModel").value = "";
        document.getElementById("scrNewBrand").value = "";
        document.getElementById("scrNewSameSearch").value = "";
        document.getElementById("scrNewSameId").value = "";
        document.getElementById("scrNewSameResults").innerHTML = "";
        const alone = document.getElementById("scrNewStandalone");
        if (alone) alone.checked = false;
        const gno = document.getElementById("scrNewGlassNo");
        if (gno) gno.value = "";
        if (SCR.devicesFor) await refreshLinkedScreen();
        loadScreens(SCR.lastQuery, true);
      } catch (err) {
        showToast(err.message, true);
      }
    });

    loadScreensMeta().then(() => loadScreens(""));
  }

  let inventoryCache = [];
  async function loadInventoryTable() {
    if (!IS_ADMIN) return;
    const q = document.getElementById("invSearch")?.value.trim() || "";
    const cat = document.getElementById("invCategory")?.value || "all";
    const tbody = document.getElementById("inventoryTableBody");
    if (!tbody) return;
    try {
      const data = await apiFetch(`api/products.php?category=${encodeURIComponent(cat)}&q=${encodeURIComponent(q)}`);
      inventoryCache = data.products || [];
      if (!inventoryCache.length) {
        tbody.innerHTML = `<tr><td colspan="${IS_ADMIN ? 9 : 7}" style="text-align:center;padding:28px;color:var(--db-muted);">${tr("لا توجد منتجات مطابقة.", "No matching products.")}</td></tr>`;
        return;
      }
      tbody.innerHTML = inventoryCache.map(p => {
        const img = p.image_path ? apiUrl(p.image_path) : fallbackImg();
        const low = p.quantity <= p.low_stock_threshold;
        const pTitle = p.display_name || p.name;
        return `\n          <tr>\n            <td><img src="${esc(img)}" onerror="aslyImgErr(this)" alt="" style="width:54px;height:54px;object-fit:cover;border-radius:12px;border:1px solid var(--db-border);background:#fff;"></td>\n            <td>\n              <strong>${esc(pTitle)}</strong>\n              <div style="font-size:0.76rem;color:var(--db-muted);">${esc(p.category_label)} • ${esc(p.condition_label)}</div>
              ${p.screen_shelf || p.screen_drawer ? `<div class="inv-place"><i class="fa-solid fa-location-dot"></i> ${esc([p.screen_shelf, p.screen_drawer].filter(Boolean).join(" - "))}</div>` : ""}\n            </td>\n            <td style="direction:ltr;font-family:monospace;font-weight:800;">${esc(p.barcode)}</td>\n            <td>\n              <span style="padding:3px 10px;border-radius:999px;font-weight:800;font-size:0.8rem;background:${low ? "#fef2f2" : "#ecfdf5"};color:${low ? "#dc2626" : "#059669"};">\n                ${p.quantity} ${low ? '<i class="fa-solid fa-triangle-exclamation"></i>' : ""}\n              </span>\n            </td>\n            ${IS_ADMIN ? `<td style="color:var(--db-muted);font-weight:700;">${fmtMoney(p.purchase_price)}</td>` : ""}\n            <td style="font-weight:900;color:var(--db-teal-800);">${fmtMoney(p.sell_price)}</td>\n            <td style="font-weight:700;color:#059669;">${fmtMoney(p.min_sell_price)}</td>\n            <td>\n              <div style="display:flex;gap:6px;flex-wrap:wrap;">\n                <button type="button" class="btn btn-ghost btn-sm" onclick="openStickerModal(${p.id})"><i class="fa-solid fa-tag"></i> ${tr("الكود", "Sticker")}</button>\n                ${p.quantity > 0 ? `<button type="button" class="btn btn-gold btn-sm" onclick="sellFromInv(${p.id})"><i class="fa-solid fa-cart-plus"></i> ${tr("بيع", "Sell")}</button>` : ""}\n                ${IS_ADMIN ? `\n                  <button type="button" class="btn btn-teal btn-sm" onclick="editFromInv(${p.id})">${tr("تعديل", "Edit")}</button>\n                  <button type="button" class="btn btn-danger btn-sm" onclick="deleteProd(${p.id})">${tr("حذف", "Delete")}</button>\n                ` : ""}\n              </div>\n            </td>\n          </tr>\n        `;
      }).join("");
    } catch (err) {
      showToast(err.message, true);
    }
  }
  document.getElementById("invSearch")?.addEventListener("input", loadInventoryTable);
  document.getElementById("invCategory")?.addEventListener("change", loadInventoryTable);
  window.openStickerModal = id => {
    const p = inventoryCache.find(x => x.id === id);
    if (!p) return;
    document.getElementById("modalStickerName").textContent = p.display_name || p.name;
    document.getElementById("modalStickerCode").textContent = p.barcode;
    renderBarcodeInto(document.getElementById("modalStickerBarcode"), p.barcode);
    window.openModal("stickerModal");
  };
  document.getElementById("btnPrintModalSticker")?.addEventListener("click", () => {
    printHtmlSnippet("Product Sticker", `<div style="text-align:center;width:250px;padding:12px;border:1.5px solid #0d9499;border-radius:10px;">${document.getElementById("modalStickerArea").innerHTML}</div>`);
  });
  window.sellFromInv = id => {
    const p = inventoryCache.find(x => x.id === id);
    if (p) {
      addToPosCart(p);
      window.switchTab("pos");
    }
  };
  window.editFromInv = id => {
    const p = inventoryCache.find(x => x.id === id);
    if (p && IS_ADMIN) {
      window.switchTab("add-product");
      window.populateProductForm(p);
    }
  };
  window.toggleLandingVis = async (id, checked) => {
    try {
      const res = await apiFetch("api/products.php", {
        method: "POST",
        json: {
          action: "toggle_landing",
          id: id,
          show_on_landing: checked ? 1 : 0
        }
      });
      showToast(res.message);
    } catch (err) {
      showToast(err.message, true);
    }
  };
  window.deleteProd = async id => {
    if (!confirm(tr("هل أنت متأكد من حذف هذا المنتج نهائياً من المخزن؟", "Permanently delete this product from inventory?"))) return;
    try {
      const res = await apiFetch("api/products.php", {
        method: "POST",
        json: {
          action: "delete",
          id: id
        }
      });
      showToast(res.message);
      loadInventoryTable();
    } catch (err) {
      showToast(err.message, true);
    }
  };
  async function loadMaintenanceList() {
    const q = document.getElementById("maintSearch")?.value.trim() || "";
    const stage = document.getElementById("maintStageFilter")?.value || "all";
    const tbody = document.getElementById("maintTableBody");
    if (!tbody) return;
    try {
      const data = await apiFetch(`api/maintenance.php?stage=${encodeURIComponent(stage)}&q=${encodeURIComponent(q)}`);
      const tickets = data.tickets || [];
      const totalUnread = tickets.reduce((a, t) => a + (t.unread_customer_notes || 0), 0);
      const navBadge = document.getElementById("maintNavBadge");
      if (navBadge) {
        navBadge.style.display = totalUnread > 0 ? "inline-block" : "none";
        navBadge.textContent = `${totalUnread} ${tr("جديد", "new")}`;
      }
      if (!tickets.length) {
        tbody.innerHTML = `<tr><td colspan="7" style="text-align:center;padding:28px;color:var(--db-muted);">${tr("لا توجد أجهزة صيانة نشطة حالياً.", "No active repair tickets right now.")}</td></tr>`;
        return;
      }
      tbody.innerHTML = tickets.map(t => {
        const wa = normalizeWa(t.customer_phone);
        return `\n          <tr>\n            <td style="direction:ltr;font-weight:900;color:var(--db-teal-800);">${esc(t.ticket_code)}</td>\n            <td>\n              <strong>${esc(t.customer_name)}</strong>\n              <div style="display:flex;gap:6px;align-items:center;margin-top:4px;flex-wrap:wrap;">\n                <a href="tel:${esc(t.customer_phone)}" class="btn btn-ghost btn-sm" style="padding:3px 8px;font-size:0.75rem;"><i class="fa-solid fa-phone"></i> ${esc(t.customer_phone)}</a>\n                ${wa ? `<a href="https://wa.me/${wa}" target="_blank" class="btn btn-emerald btn-sm" style="padding:3px 8px;font-size:0.75rem;"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a>` : ""}\n                ${t.customer_email ? `<span title="${esc(t.customer_email)}" style="font-size:0.74rem;color:#059669;font-weight:700;"><i class="fa-solid fa-envelope"></i> Email</span>` : ""}\n              </div>\n            </td>\n            <td>\n              <strong>${esc(t.device_model)}</strong>\n              <div style="font-size:0.78rem;color:var(--db-muted);max-width:220px;">${esc(t.problem_description)}</div>\n            </td>\n            <td>\n              <span style="padding:4px 12px;border-radius:999px;background:var(--db-gold-50);color:var(--db-gold-600);border:1px solid rgba(228,180,83,0.45);font-weight:800;font-size:0.78rem;">\n                ${esc(t.stage_title)}\n              </span>\n            </td>\n            <td>\n              <div style="font-weight:800;">${fmtMoney(t.estimated_cost)}</div>\n              <div style="font-size:0.75rem;color:var(--db-muted);">${tr("عربون:", "Dep:")} ${fmtMoney(t.deposit_paid)}</div>\n            </td>\n            <td>\n              ${t.unread_customer_notes > 0 ? `<span class="badge-alert"><i class="fa-solid fa-comment-dots"></i> ${t.unread_customer_notes} ${tr("ملاحظة!", "new!")}</span>` : `<span style="font-size:0.78rem;color:var(--db-muted);">—</span>`}\n            </td>\n            <td>\n              <button type="button" class="btn btn-teal btn-sm" onclick="openMaintTicket(${t.id})">${tr("إدارة المراحل / QR / تسليم", "Stages / QR / Deliver")}</button>\n            </td>\n          </tr>\n        `;
      }).join("");
    } catch (err) {
      showToast(err.message, true);
    }
  }
  document.getElementById("maintSearch")?.addEventListener("input", loadMaintenanceList);
  document.getElementById("maintStageFilter")?.addEventListener("change", loadMaintenanceList);
  document.getElementById("btnOpenNewMaint")?.addEventListener("click", () => window.openModal("newMaintModal"));
  document.getElementById("newMaintForm")?.addEventListener("submit", async e => {
    e.preventDefault();
    const fd = new FormData(e.currentTarget);
    const payload = Object.fromEntries(fd.entries());
    payload.action = "create";
    try {
      const res = await apiFetch("api/maintenance.php", {
        method: "POST",
        json: payload
      });
      showToast(res.message);
      e.currentTarget.reset();
      window.closeModal("newMaintModal");
      await loadMaintenanceList();
      window.openMaintTicket(res.ticket.id);
    } catch (err) {
      showToast(err.message, true);
    }
  });
  window.openMaintTicket = async id => {
    try {
      const res = await apiFetch(`api/maintenance.php?action=details&id=${id}`);
      const t = res.ticket;
      const stages = res.stages || {};
      const notes = res.notes || [];
      const wa = normalizeWa(t.customer_phone);
      const waTrackMsg = EN ? `Hello ${t.customer_name},\nYour device (${t.device_model}) is registered at *${CFG.store.nameEn}* Repair Lab.\nTicket: ${t.ticket_code}\nStage: ${t.stage_title}\n\nTrack live stages & reply here:\n${t.tracking_url}` : `مرحباً أستاذ/ ${t.customer_name}\nتم تسجيل جهازكم (${t.device_model}) بقسم الصيانة في *${CFG.store.nameAr}*\nرقم التذكرة: ${t.ticket_code}\nالمرحلة الحالية: ${t.stage_title}\n\nيمكنك متابعة مراحل الصيانة لحظة بلحظة وإضافة أي ملاحظات عبر الرابط التالي:\n${t.tracking_url}`;
      document.getElementById("mdModalTitle").innerHTML = `<i class="fa-solid fa-screwdriver-wrench"></i> ${esc(t.ticket_code)} — ${esc(t.device_model)}`;
      const stageOptions = Object.entries(stages).filter(([k]) => k !== "delivered").map(([k, st]) => `<option value="${esc(k)}" ${t.current_stage === k ? "selected" : ""}>${st.order}. ${esc(st.title)}</option>`).join("");
      const notesHtml = notes.map(n => `\n        <div style="padding:10px 14px;border-radius:12px;margin-bottom:8px;background:${n.sender_type === "admin" ? "#effafa" : "#fffbf0"};border-inline-start:4px solid ${n.sender_type === "admin" ? "#14b4b8" : "#e4b453"};">\n          <div style="display:flex;justify-content:space-between;font-size:0.76rem;color:#475569;margin-bottom:4px;">\n            <strong><i class="fa-solid ${n.sender_type === "admin" ? "fa-user-gear" : "fa-user"}"></i> ${esc(n.sender_name)} — [${esc(stages[n.stage_key]?.title || n.stage_key)}]</strong>\n            <span style="direction:ltr;">${esc(n.created_at)}</span>\n          </div>\n          <div style="font-size:0.88rem;color:#1e293b;">${esc(n.note_text)}</div>\n        </div>\n      `).join("");
      const body = document.getElementById("maintDetailBody");
      body.innerHTML = `\n        <div style="display:grid;grid-template-columns:1.3fr 0.7fr;gap:18px;margin-bottom:20px;">\n          <div style="background:var(--db-bg);padding:16px;border-radius:16px;border:1px solid var(--db-border);font-size:0.88rem;">\n            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px;padding-bottom:10px;border-bottom:1px solid var(--db-border);">\n              <strong style="font-size:1rem;color:var(--db-text);"><i class="fa-solid fa-user"></i> ${esc(t.customer_name)}</strong>\n              <div style="display:flex;gap:6px;flex-wrap:wrap;">\n                <a href="tel:${esc(t.customer_phone)}" class="btn btn-teal btn-sm"><i class="fa-solid fa-phone"></i> ${esc(t.customer_phone)}</a>\n                ${wa ? `<a href="https://wa.me/${wa}?text=${encodeURIComponent(waTrackMsg)}" target="_blank" class="btn btn-emerald btn-sm"><i class="fa-brands fa-whatsapp"></i> WhatsApp QR Link</a>` : ""}\n              </div>\n            </div>\n            <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">\n              <div><strong>${tr("هاتف بديل:", "Alt Phone:")}</strong> ${esc(t.customer_alt_phone || "—")}</div>\n              <div><strong>Email:</strong> ${esc(t.customer_email || "—")}</div>\n              <div><strong>${tr("تفاصيل:", "Details:")}</strong> ${esc(t.customer_details || "—")}</div>\n              <div><strong>${tr("باسورد الفحص:", "Passcode:")}</strong> <span style="background:#fef2f2;color:#b91c1c;padding:1px 8px;border-radius:6px;font-weight:800;">${esc(t.device_passcode || "—")}</span></div>\n              <div><strong>${tr("المواصفات:", "Specs:")}</strong> ${esc(t.device_specs || "—")}</div>\n              <div><strong>${tr("الحالة عند الاستلام:", "Condition:")}</strong> ${esc(t.physical_condition || "—")}</div>\n            </div>\n            <div style="margin-top:10px;padding:8px 12px;background:#fff;border-radius:10px;border:1px solid var(--db-border);">\n              <strong>${tr("العطل المسجل:", "Reported Issue:")}</strong> ${esc(t.problem_description)}\n            </div>\n          </div>\n\n          <div style="background:#ffffff;border:2px dashed var(--db-teal-700);border-radius:16px;padding:14px;text-align:center;" id="maintReceiptPrintArea">\n            <strong style="color:#0d9499;font-size:0.9rem;">ASLY | أصلي TECH STORE</strong>\n            <div style="font-size:0.76rem;color:#64748b;">${tr("إيصال متابعة صيانة بالـ QR", "Live QR Repair Receipt")}</div>\n            <div id="maintTicketQrMount" style="margin:8px auto;"></div>\n            <div style="font-family:monospace;font-weight:900;font-size:0.95rem;color:#1e293b;">${esc(t.ticket_code)}</div>\n            <div style="font-size:0.78rem;margin:4px 0;">${esc(t.device_model)}</div>\n            <div style="font-size:0.74rem;color:#64748b;">${tr("امسح الرمز بكاميرا هاتفك لمتابعة المراحل", "Scan QR with phone camera for live status")}</div>\n            <div style="margin-top:10px;display:flex;gap:6px;justify-content:center;" class="no-print">\n              <button type="button" class="btn btn-teal btn-sm" id="btnPrintMaintReceipt"><i class="fa-solid fa-print"></i> ${tr("طباعة QR", "Print QR")}</button>\n              <a href="${esc(t.tracking_url)}" target="_blank" class="btn btn-ghost btn-sm">${tr("معاينة صفحة العميل", "Preview Portal")}</a>\n            </div>\n          </div>\n        </div>\n\n        <div style="background:var(--db-teal-50);padding:16px;border-radius:16px;border:1px solid var(--db-teal-100);margin-bottom:18px;">\n          <strong style="display:block;margin-bottom:10px;color:var(--db-teal-800);"><i class="fa-solid fa-arrows-rotate"></i> ${tr("نقل الجهاز لمرحلة جديدة / إضافة ملاحظة للعميل", "Update Repair Stage / Add Engineer Note")} ${t.customer_email ? '<i class="fa-solid fa-envelope-circle-check"></i>' : ""}</strong>\n          <form id="updateMaintStageForm" style="display:grid;grid-template-columns:1fr 1.5fr auto;gap:10px;align-items:end;">\n            <div>\n              <label style="font-size:0.78rem;font-weight:700;">${tr("المرحلة الحالية", "Stage")}</label>\n              <select name="stage_key" class="form-control">${stageOptions}</select>\n            </div>\n            <div>\n              <label style="font-size:0.78rem;font-weight:700;">${tr("ملاحظة المهندس", "Engineer Report / Note")}</label>\n              <input type="text" name="note_text" class="form-control" placeholder="${tr("اكتب ما تم إنجازه...", "Write diagnostic/repair update...")}">\n            </div>\n            <button type="submit" class="btn btn-teal">${tr("تحديث المرحلة", "Update Stage")}</button>\n          </form>\n        </div>\n\n        <div style="margin-bottom:20px;">\n          <h4 style="margin:0 0 10px;color:var(--db-text);"><i class="fa-solid fa-comments"></i> ${tr("سجل المراحل والتعليقات المتبادلة", "Stage History & Mutual Notes")}</h4>\n          <div style="max-height:240px;overflow-y:auto;">${notesHtml || `<p style="color:var(--db-muted);">—</p>`}</div>\n        </div>\n\n        <div style="background:linear-gradient(135deg,#effafa 0%,#fffbf0 100%);color:var(--db-text);padding:18px 20px;border-radius:18px;border:1.5px solid var(--db-gold-500);">\n          <strong style="color:var(--db-teal-800);display:block;margin-bottom:6px;font-size:1rem;"><i class="fa-solid fa-circle-check"></i> ${tr("التسليم النهائي للجهاز (حفظ الإيراد + مسح بيانات الجهاز نهائياً)", "Final Handover (Record Revenue + Permanently Wipe Device Data)")}</strong>\n          <p style="margin:0 0 12px;font-size:0.82rem;color:var(--db-muted);">${tr("بمجرد تأكيد التسليم، يُسجّل المبلغ المدفوع في حسابات اليوم وتُمسح كافة تفاصيل الجهاز والعميل والملاحظات نهائياً.", "Confirming delivery logs the paid amount into daily revenue and permanently deletes all personal device & customer records.")}</p>\n          <form id="deliverWipeForm" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;">\n            <div style="flex:1;min-width:150px;">\n              <label style="font-size:0.78rem;font-weight:800;display:block;margin-bottom:4px;">${tr("إجمالي المبلغ المحصل *", "Final Paid Amount *")}</label>\n              <input type="number" step="0.01" min="0" name="final_paid_amount" value="${t.estimated_cost}" class="form-control" required style="font-weight:900;">\n            </div>\n            ${IS_ADMIN ? `\n            <div style="flex:1;min-width:140px;">\n              <label style="font-size:0.78rem;font-weight:700;display:block;margin-bottom:4px;">${tr("تكلفة قطع الغيار الفعلية", "Actual Parts Cost")}</label>\n              <input type="number" step="0.01" min="0" name="parts_cost" value="${t.parts_cost || 0}" class="form-control">\n            </div>` : ""}\n            <div style="min-width:140px;">\n              <label style="font-size:0.78rem;font-weight:700;display:block;margin-bottom:4px;">${tr("طريقة الدفع", "Payment Method")}</label>\n              <select name="payment_method" class="form-control">\n                <option value="cash">${tr("نقدي (كاش)", "Cash")}</option>\n                <option value="vodafone_cash">${tr("فودافون كاش", "Vodafone Cash")}</option>\n                <option value="instapay">InstaPay</option>\n              </select>\n            </div>\n            <button type="submit" class="btn btn-gold">${tr("تسليم الجهاز ومسح بياناته", "Deliver & Wipe Data")}</button>\n          </form>\n        </div>\n      `;
      renderQrInto(document.getElementById("maintTicketQrMount"), t.tracking_url, 3);
      window.openModal("maintDetailModal");
      loadMaintenanceList();
      document.getElementById("btnPrintMaintReceipt")?.addEventListener("click", () => {
        const clone = document.getElementById("maintReceiptPrintArea").cloneNode(true);
        clone.querySelector(".no-print")?.remove();
        printHtmlSnippet(`Receipt ${t.ticket_code}`, `<div style="text-align:center;width:270px;padding:14px;border:1.5px solid #0d9499;border-radius:12px;">${clone.innerHTML}</div>`);
      });
      document.getElementById("updateMaintStageForm")?.addEventListener("submit", async ev => {
        ev.preventDefault();
        const fd = new FormData(ev.currentTarget);
        try {
          const r = await apiFetch("api/maintenance.php", {
            method: "POST",
            json: {
              action: "update_stage",
              id: t.id,
              stage_key: fd.get("stage_key"),
              note_text: fd.get("note_text")
            }
          });
          showToast(r.message);
          window.openMaintTicket(t.id);
        } catch (err) {
          showToast(err.message, true);
        }
      });
      document.getElementById("deliverWipeForm")?.addEventListener("submit", async ev => {
        ev.preventDefault();
        if (!confirm(tr("تأكيد تسليم الجهاز للعميل؟ سيتم حفظ المبلغ المدفوع في إيرادات اليوم ومسح كافة بيانات التذكرة نهائياً!", "Confirm final delivery? Paid revenue will be recorded and all personal ticket records permanently wiped!"))) return;
        const fd = new FormData(ev.currentTarget);
        try {
          const r = await apiFetch("api/maintenance.php", {
            method: "POST",
            json: {
              action: "deliver_and_wipe",
              id: t.id,
              final_paid_amount: fd.get("final_paid_amount"),
              parts_cost: fd.get("parts_cost"),
              payment_method: fd.get("payment_method")
            }
          });
          showToast(r.message);
          window.closeModal("maintDetailModal");
          loadMaintenanceList();
        } catch (err) {
          showToast(err.message, true);
        }
      });
    } catch (err) {
      showToast(err.message, true);
    }
  };
  let usersCache = [];
  async function loadUsersList() {
    if (!IS_ADMIN) return;
    try {
      const data = await apiFetch("api/users.php");
      usersCache = data.users || [];
      const tbody = document.getElementById("usersTableBody");
      if (!tbody) return;
      tbody.innerHTML = usersCache.map(u => `\n        <tr>\n          <td><strong>${esc(u.full_name)}</strong></td>\n          <td style="direction:ltr;font-weight:700;">@${esc(u.username)}</td>\n          <td>\n            <span class="role-pill ${u.role === "admin" ? "role-admin" : "role-staff"}">\n              <i class="fa-solid ${u.role === "admin" ? "fa-user-shield" : "fa-id-badge"}"></i> ${u.role === "admin" ? "Admin" : "Staff"}\n            </span>\n          </td>\n          <td style="direction:ltr;">${esc(u.phone || "—")}</td>\n          <td>${Number(u.is_active) === 1 ? `<span style="color:#059669;font-weight:800;">${tr("نشط", "Active")}</span>` : `<span style="color:#dc2626;font-weight:800;">${tr("معطل", "Disabled")}</span>`}</td>\n          <td style="direction:ltr;font-size:0.8rem;">${esc(u.created_at)}</td>\n          <td>\n            <button type="button" class="btn btn-teal btn-sm" onclick="editUser(${u.id})">${tr("تعديل", "Edit")}</button>\n            ${u.id !== CFG.user.id ? `<button type="button" class="btn btn-danger btn-sm" onclick="deleteUser(${u.id})">${tr("حذف", "Delete")}</button>` : ""}\n          </td>\n        </tr>\n      `).join("");
    } catch (err) {
      showToast(err.message, true);
    }
  }
  if (IS_ADMIN) {
    document.getElementById("btnAddUserModal")?.addEventListener("click", () => {
      document.getElementById("userSaveForm").reset();
      document.getElementById("uFormId").value = "0";
      document.getElementById("uPassHint").textContent = tr("(مطلوبة - 6 أحرف على الأقل)", "(Required — min 6 chars)");
      document.getElementById("uFormPassword").required = true;
      window.openModal("userModal");
    });
    window.editUser = id => {
      const u = usersCache.find(x => Number(x.id) === id);
      if (!u) return;
      document.getElementById("uFormId").value = u.id;
      document.getElementById("uFormFullName").value = u.full_name;
      document.getElementById("uFormUsername").value = u.username;
      document.getElementById("uFormPassword").value = "";
      document.getElementById("uFormPassword").required = false;
      document.getElementById("uPassHint").textContent = tr("(اتركها فارغة لعدم التغيير)", "(Leave blank to keep unchanged)");
      document.getElementById("uFormRole").value = u.role;
      document.getElementById("uFormPhone").value = u.phone || "";
      document.getElementById("uFormActive").checked = Number(u.is_active) === 1;
      window.openModal("userModal");
    };
    window.deleteUser = async id => {
      if (!confirm(tr("حذف هذا الحساب نهائياً؟", "Delete this account?"))) return;
      try {
        const res = await apiFetch("api/users.php", {
          method: "POST",
          json: {
            action: "delete",
            id: id
          }
        });
        showToast(res.message);
        loadUsersList();
      } catch (err) {
        showToast(err.message, true);
      }
    };
    document.getElementById("userSaveForm")?.addEventListener("submit", async e => {
      e.preventDefault();
      const fd = new FormData(e.currentTarget);
      const payload = Object.fromEntries(fd.entries());
      payload.action = "save";
      payload.is_active = document.getElementById("uFormActive").checked ? 1 : 0;
      try {
        const res = await apiFetch("api/users.php", {
          method: "POST",
          json: payload
        });
        showToast(res.message);
        window.closeModal("userModal");
        loadUsersList();
      } catch (err) {
        showToast(err.message, true);
      }
    });
    let channelsCache = [];
    window.loadSettingsData = async () => {
      try {
        const data = await apiFetch("api/settings.php");
        const s = data.settings || {};
        channelsCache = data.channels || [];
        Object.entries(s).forEach(([k, v]) => {
          const el = document.getElementById(`set_${k}`);
          if (el) el.value = v ?? "";
        });
        const tbody = document.getElementById("channelsTableBody");
        if (tbody) {
          tbody.innerHTML = channelsCache.map(ch => `\n            <tr>\n              <td><strong>${esc(ch.channel_type)}</strong></td>\n              <td>${esc(ch.label)}</td>\n              <td style="direction:ltr;font-weight:700;">${esc(ch.value)}</td>\n              <td style="direction:ltr;font-size:0.78rem;max-width:190px;overflow:hidden;text-overflow:ellipsis;">${esc(ch.url || "")}</td>\n              <td>${ch.sort_order}</td>\n              <td>${Number(ch.is_active) === 1 ? `<span style="color:#059669;font-weight:800;">${tr("ظاهر", "Visible")}</span>` : `<span style="color:#94a3b8;">${tr("مخفي", "Hidden")}</span>`}</td>\n              <td>\n                <button type="button" class="btn btn-teal btn-sm" onclick="editChannel(${ch.id})">${tr("تعديل", "Edit")}</button>\n                <button type="button" class="btn btn-danger btn-sm" onclick="deleteChannel(${ch.id})">${tr("حذف", "Delete")}</button>\n              </td>\n            </tr>\n          `).join("");
        }
      } catch (err) {
        showToast(err.message, true);
      }
    };
    document.getElementById("settingsSaveForm")?.addEventListener("submit", async e => {
      e.preventDefault();
      const fd = new FormData(e.currentTarget);
      const settingsObj = Object.fromEntries(fd.entries());
      try {
        const res = await apiFetch("api/settings.php", {
          method: "POST",
          json: {
            action: "save_settings",
            settings: settingsObj
          }
        });
        showToast(res.message);
      } catch (err) {
        showToast(err.message, true);
      }
    });
    document.getElementById("btnAddChannelModal")?.addEventListener("click", () => {
      document.getElementById("channelSaveForm").reset();
      document.getElementById("chFormId").value = "0";
      window.openModal("channelModal");
    });
    window.editChannel = id => {
      const ch = channelsCache.find(x => Number(x.id) === id);
      if (!ch) return;
      document.getElementById("chFormId").value = ch.id;
      document.getElementById("chFormType").value = ch.channel_type;
      document.getElementById("chFormSort").value = ch.sort_order;
      document.getElementById("chFormLabel").value = ch.label;
      document.getElementById("chFormValue").value = ch.value;
      document.getElementById("chFormUrl").value = ch.url || "";
      document.getElementById("chFormActive").checked = Number(ch.is_active) === 1;
      window.openModal("channelModal");
    };
    window.deleteChannel = async id => {
      if (!confirm(tr("حذف وسيلة التواصل هذه؟", "Delete this contact channel?"))) return;
      try {
        const res = await apiFetch("api/settings.php", {
          method: "POST",
          json: {
            action: "delete_channel",
            id: id
          }
        });
        showToast(res.message);
        window.loadSettingsData();
      } catch (err) {
        showToast(err.message, true);
      }
    };
    document.getElementById("channelSaveForm")?.addEventListener("submit", async e => {
      e.preventDefault();
      const fd = new FormData(e.currentTarget);
      const payload = Object.fromEntries(fd.entries());
      payload.action = "save_channel";
      payload.is_active = document.getElementById("chFormActive").checked ? 1 : 0;
      try {
        const res = await apiFetch("api/settings.php", {
          method: "POST",
          json: payload
        });
        showToast(res.message);
        window.closeModal("channelModal");
        window.loadSettingsData();
      } catch (err) {
        showToast(err.message, true);
      }
    });
    document.getElementById("btnSendTestEmail")?.addEventListener("click", async () => {
      const to = document.getElementById("testEmailRecipient").value.trim();
      if (!to) {
        showToast(tr("أدخل بريداً إلكترونياً للتجربة أولاً", "Enter a recipient email first"), true);
        return;
      }
      try {
        const res = await apiFetch("api/settings.php", {
          method: "POST",
          json: {
            action: "test_email",
            to_email: to
          }
        });
        showToast(res.message);
      } catch (err) {
        showToast(err.message, true);
      }
    });
    document.getElementById("btnViewEmailLogs")?.addEventListener("click", async () => {
      try {
        const res = await apiFetch("api/settings.php?action=email_logs");
        const logs = res.logs || [];
        const body = document.getElementById("emailLogsBody");
        body.innerHTML = logs.length ? logs.map(l => `\n              <details style="border:1px solid var(--db-border);border-radius:14px;padding:12px 16px;margin-bottom:10px;background:var(--db-bg);">\n                <summary style="cursor:pointer;font-weight:800;color:var(--db-text);">\n                  <i class="fa-solid fa-envelope" style="color:#0d9499;"></i> ${esc(l.recipient_email)} — ${esc(l.subject)} <span style="font-size:0.75rem;color:#059669;">[${esc(l.status)} • ${esc(l.created_at)}]</span>\n                </summary>\n                <div style="margin-top:12px;border-top:1px solid var(--db-border);padding-top:12px;">\n                  ${l.error_message ? `<div style="color:#dc2626;margin-bottom:8px;">SMTP Error: ${esc(l.error_message)}</div>` : ""}\n                  <iframe srcdoc="${esc(l.body_preview || "")}" style="width:100%;height:340px;border:1px solid var(--db-border);border-radius:10px;background:#fff;"></iframe>\n                </div>\n              </details>\n            `).join("") : `<p style="text-align:center;color:var(--db-muted);padding:24px;">${tr("لا توجد رسائل مسجلة بعد.", "No email logs yet.")}</p>`;
        window.openModal("emailLogsModal");
      } catch (err) {
        showToast(err.message, true);
      }
    });
  }
  async function checkBarcodeForAddProduct(rawCode) {
    const code = normalizeScannedCode(rawCode, true);
    if (!code) return;
    const inp = document.getElementById("prodBarcode");
    if (inp) inp.value = code;
    const typeEl = document.getElementById("prodCodeType");
    if (typeEl) typeEl.value = isAslyCode(code) ? "qr" : "barcode";
    updateLiveStickerPreview();
    pulseScannerPill();
    try {
      const check = await apiFetch(`api/scanner.php?action=lookup&code=${encodeURIComponent(code)}`);
      const alertEl = document.getElementById("existingProdAlert");
      if (check.found && check.product) {
        playScanBeep();
        if (alertEl) {
          alertEl.style.display = "block";
          alertEl.innerHTML = `<i class="fa-solid fa-bell"></i> ${tr("هذا الكود مسجل مسبقاً للمنتج:", "Already registered to:")} <strong>${esc(check.product.name)}</strong> (${check.product.quantity})
            <button type="button" class="btn btn-teal btn-sm" style="margin-inline-start:8px;" id="btnLoadScannedProd">${tr("تعديل / زيادة الكمية", "Load to Edit")}</button>`;
          document.getElementById("btnLoadScannedProd")?.addEventListener("click", () => window.populateProductForm(check.product));
        }
        showGlobalScanHud(`<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
          <div style="display:flex;align-items:center;gap:10px;"><i class="fa-solid fa-bell" style="color:var(--db-gold-600);font-size:1.3rem;"></i><strong>${tr("الكود مسجل مسبقاً:", "Code already exists:")} ${esc(check.product.name)}</strong></div>
          <div style="display:flex;gap:6px;">
            <button type="button" class="btn btn-teal btn-sm" id="hudBtnEditExisting">${tr("تحميل للتعديل", "Load to Edit")}</button>
            <button type="button" class="btn btn-ghost btn-sm" data-close-hud="1"><i class="fa-solid fa-xmark"></i></button>
          </div>
        </div>`, "hud-success", 6500);
        document.getElementById("hudBtnEditExisting")?.addEventListener("click", () => window.populateProductForm(check.product));
      } else {
        playScanBeep();
        if (alertEl) alertEl.style.display = "none";
        document.getElementById("prodName")?.focus();
        showGlobalScanHud(`<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;">
          <div style="display:flex;align-items:center;gap:10px;"><i class="fa-solid fa-circle-check" style="color:#059669;font-size:1.35rem;"></i><strong>${tr("تم التقاط كود المنتج الجديد:", "Captured new product code:")} <span style="direction:ltr;display:inline-block;">${esc(code)}</span></strong></div>
          <button type="button" class="btn btn-ghost btn-sm" data-close-hud="1"><i class="fa-solid fa-xmark"></i></button>
        </div>`, "hud-success", 4500);
      }
    } catch (_) {}
  }
  document.getElementById("prodBarcode")?.addEventListener("keydown", e => {
    if (e.key === "Enter") {
      e.preventDefault();
      checkBarcodeForAddProduct(e.target.value);
    }
  });
  let lastGlobalProductScanned = null;
  window.quickSellGlobalScanned = () => {
    if (!lastGlobalProductScanned) return;
    window.switchTab("pos");
    setTimeout(() => {
      addToPosCart(lastGlobalProductScanned, { viaScan: true });
    }, 120);
  };
  window.quickInspectGlobalScanned = code => {
    window.switchTab("quick-scanner");
    const inp = document.getElementById("quickCodeInput");
    if (inp) inp.value = code;
    lookupQuickPrice(code);
  };
  async function handleAnywhereScan(rawScan) {
    const code = normalizeScannedCode(rawScan, true);
    if (!code || code.length < 3) return;
    pulseScannerPill();
    const tab = getActiveTabName();
    if (tab === "pos") {
      await lookupAndAddPosCode(code);
      return;
    }
    if (tab === "add-product" && IS_ADMIN) {
      await checkBarcodeForAddProduct(code);
      return;
    }
    if (tab === "screens") {
      playScanBeep();
      const scrInp = document.getElementById("screenModelSearch");
      if (scrInp) scrInp.value = code;
      try {
        const scrRes = await apiFetch(`api/screens.php?action=lookup&code=${encodeURIComponent(code)}`);
        if (scrRes.found && scrRes.screen) {
          paintScreens([ scrRes.screen ], tr("نتيجة المسح", "Scanned protector"));
          showGlobalScanHud(`<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
            <div style="display:flex;align-items:center;gap:10px;"><i class="fa-solid fa-mobile-screen" style="color:#059669;font-size:1.3rem;"></i><strong>${esc(scrRes.screen.display_name)}</strong> <span style="font-size:0.82rem;color:var(--db-muted);">${esc(scrRes.screen.place_label || "")} • ${tr("المتاح", "Stock")}: ${scrRes.screen.quantity}</span></div>
            <button type="button" class="btn btn-ghost btn-sm" data-close-hud="1"><i class="fa-solid fa-xmark"></i></button>
          </div>`, "hud-success", 4200);
        } else {
          await searchScreensByModel(code);
        }
      } catch (err) {
        showToast(err.message, true);
      }
      return;
    }
    if (tab === "quick-scanner") {
      playScanBeep();
      const qInp = document.getElementById("quickCodeInput");
      if (qInp) qInp.value = code;
      await lookupQuickPrice(code);
      showGlobalScanHud(`<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;">
        <div style="display:flex;align-items:center;gap:10px;"><i class="fa-solid fa-barcode" style="color:#059669;font-size:1.3rem;"></i><strong>${tr("تم فحص الكود:", "Scanned Code:")} <span style="direction:ltr;display:inline-block;">${esc(code)}</span></strong></div>
        <button type="button" class="btn btn-ghost btn-sm" data-close-hud="1"><i class="fa-solid fa-xmark"></i></button>
      </div>`, "hud-success", 3600);
      return;
    }
    try {
      const res = await apiFetch(`api/scanner.php?action=lookup&code=${encodeURIComponent(code)}`);
      if (res.is_maintenance_ticket && res.ticket) {
        playScanBeep();
        await window.switchTab("maintenance");
        await window.openMaintTicket(res.ticket.id);
        showGlobalScanHud(`<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;">
          <div style="display:flex;align-items:center;gap:10px;"><i class="fa-solid fa-screwdriver-wrench" style="color:#059669;font-size:1.35rem;"></i><strong>${tr("تم فتح تذكرة الصيانة مباشرة:", "Opened Repair Ticket:")} ${esc(res.ticket.ticket_code)} (${esc(res.ticket.device_model)})</strong></div>
          <button type="button" class="btn btn-ghost btn-sm" data-close-hud="1"><i class="fa-solid fa-xmark"></i></button>
        </div>`, "hud-success", 5000);
        return;
      }
      if (res.found && res.product) {
        playScanBeep();
        const p = res.product;
        lastGlobalProductScanned = p;
        const pName = p.display_name || p.name;
        if (tab === "inventory" && IS_ADMIN) {
          const invInp = document.getElementById("invSearch");
          if (invInp) invInp.value = p.barcode;
          loadInventoryTable();
        }
        showGlobalScanHud(`<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
          <div style="display:flex;align-items:center;gap:10px;">
            <i class="fa-solid fa-circle-check" style="color:#059669;font-size:1.45rem;"></i>
            <div>
              <strong style="font-size:0.95rem;color:var(--db-text);">${esc(pName)}</strong>
              <div style="font-size:0.8rem;color:var(--db-muted);">${tr("سعر البيع:", "Selling Price:")} <strong style="color:var(--db-teal-800);font-size:0.95rem;">${fmtMoney(p.sell_price)}</strong> • ${tr("المتاح:", "Stock:")} <strong>${p.quantity}</strong></div>
            </div>
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;">
            ${p.quantity > 0 ? `<button type="button" class="btn btn-teal btn-sm" onclick="quickSellGlobalScanned()"><i class="fa-solid fa-cart-plus"></i> ${tr("إضافة للفاتورة الآن", "Add to Invoice")}</button>` : ""}
            <button type="button" class="btn btn-gold btn-sm" onclick="quickInspectGlobalScanned('${esc(p.barcode)}')"><i class="fa-solid fa-magnifying-glass"></i> ${tr("كاشف السعر", "Price View")}</button>
            <button type="button" class="btn btn-ghost btn-sm" data-close-hud="1"><i class="fa-solid fa-xmark"></i></button>
          </div>
        </div>`, "hud-success", 8000);
      } else {
        playScanErrorTone();
        const cTxt = res.scanned_code || code;
        showGlobalScanHud(`<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
          <div style="display:flex;align-items:center;gap:10px;">
            <i class="fa-solid fa-circle-exclamation" style="color:#dc2626;font-size:1.35rem;"></i>
            <strong>${tr("الكود الممسوح غير مسجل بالمخزن:", "Scanned code not registered:")} <span style="direction:ltr;display:inline-block;">${esc(cTxt)}</span></strong>
          </div>
          <div style="display:flex;gap:6px;">
            ${IS_ADMIN ? `<button type="button" class="btn btn-teal btn-sm" onclick="prefillNewProductCode('${esc(cTxt)}')"><i class="fa-solid fa-plus"></i> ${tr("تسجيل كمنتج جديد", "Register Product")}</button>` : ""}
            <button type="button" class="btn btn-ghost btn-sm" data-close-hud="1"><i class="fa-solid fa-xmark"></i></button>
          </div>
        </div>`, "hud-error", 6500);
      }
    } catch (err) {
      playScanErrorTone();
      showToast(err.message, true);
    }
  }
  function initGlobalAnywhereScanner() {
    const dedicatedScanIds = new Set([ "posSearchInput", "quickCodeInput", "prodBarcode" ]);
    let freeBuf = "";
    let freeLastTs = 0;
    let freeFirstTs = 0;
    let fieldBurst = "";
    let fieldLastTs = 0;
    let fieldTarget = null;

    window.addEventListener("keydown", e => {
      if (e.ctrlKey || e.metaKey || e.altKey) return;
      const now = performance.now();
      const target = e.target;
      const tag = target && target.tagName ? target.tagName.toUpperCase() : "";
      const isTextInput = (tag === "INPUT" && ![ "checkbox", "radio", "file", "button", "submit", "reset", "range", "color" ].includes((target.type || "").toLowerCase()) && !target.readOnly) || tag === "TEXTAREA" || (target && target.isContentEditable);

      if (!isTextInput) {
        if (e.key === "Enter" || e.key === "Tab") {
          if (freeBuf.length >= 3 && now - freeLastTs < 250 && now - freeFirstTs < 2200) {
            e.preventDefault();
            e.stopPropagation();
            const captured = freeBuf;
            freeBuf = "";
            handleAnywhereScan(captured);
          } else {
            freeBuf = "";
          }
          return;
        }
        if (e.key.length === 1) {
          if (now - freeLastTs > 150) {
            freeBuf = e.key;
            freeFirstTs = now;
          } else {
            freeBuf += e.key;
          }
          freeLastTs = now;
        }
        return;
      }

      if (target && dedicatedScanIds.has(target.id)) {
        return;
      }
      if (target && (target.type || "").toLowerCase() === "password") {
        return;
      }

      if (e.key === "Enter") {
        if (fieldTarget === target && fieldBurst.length >= 5 && now - fieldLastTs <= 65) {
          e.preventDefault();
          e.stopPropagation();
          const scanned = fieldBurst;
          fieldBurst = "";
          if (typeof target.value === "string" && target.value.endsWith(scanned)) {
            target.value = target.value.slice(0, target.value.length - scanned.length);
            target.dispatchEvent(new Event("input", { bubbles: true }));
          }
          handleAnywhereScan(scanned);
        } else {
          fieldBurst = "";
        }
        return;
      }
      if (e.key.length === 1) {
        if (fieldTarget === target && now - fieldLastTs <= 45) {
          fieldBurst += e.key;
        } else {
          fieldTarget = target;
          fieldBurst = e.key;
        }
        fieldLastTs = now;
      } else if (e.key !== "Shift") {
        fieldBurst = "";
      }
    }, true);
  }
  document.addEventListener("DOMContentLoaded", () => {
    renderPosCart(false);
    initGlobalAnywhereScanner();
    if (IS_ADMIN) {
      loadOverviewReport();
    } else {
      document.getElementById("quickCodeInput")?.focus();
    }
  });
})();
