/* 全家人記帳系統 — 對象分攤編輯器（純 Vanilla JS、CSP 安全、整數分運算、支援多幣別換算） */
(function () {
  'use strict';

  function parseCents(raw) {
    if (typeof raw !== 'string') return null;
    var s = raw.trim().replace(/,/g, '');
    if (s === '') return null;
    var m = /^(\d{1,10})(?:\.(\d{1,2}))?$/.exec(s);
    if (!m) return null;
    var dollars = parseInt(m[1], 10);
    var centsPart = m[2] ? parseInt((m[2] + '00').slice(0, 2), 10) : 0;
    return dollars * 100 + centsPart;
  }

  function parseRateBasisPoints(raw) {
    if (typeof raw !== 'string') return null;
    var s = raw.trim();
    if (s === '') return null;
    var m = /^(\d{1,10})(?:\.(\d{1,4}))?$/.exec(s);
    if (!m) return null;
    var intPart = parseInt(m[1], 10);
    var fracPart = m[2] ? parseInt((m[2] + '0000').slice(0, 4), 10) : 0;
    var bp = intPart * 10000 + fracPart;
    if (bp < 1 || bp > 100000000) return null;
    return bp;
  }

  function convertForeignToTwdCents(foreignCents, rateBp) {
    if (typeof BigInt === 'function') {
      var res = (BigInt(foreignCents) * BigInt(rateBp) + BigInt(5000)) / BigInt(10000);
      var num = Number(res);
      return Number.isSafeInteger(num) ? num : null;
    }
    return Math.floor((foreignCents * rateBp + 5000) / 10000);
  }

  function formatDisplay(cents) {
    var neg = cents < 0;
    var abs = Math.abs(cents);
    var dollars = Math.floor(abs / 100);
    var rem = abs % 100;
    var dStr = String(dollars).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    var cStr = rem < 10 ? '0' + rem : String(rem);
    return (neg ? '-' : '') + dStr + '.' + cStr;
  }

  function formatInput(cents) {
    var abs = Math.abs(cents);
    var dollars = Math.floor(abs / 100);
    var rem = abs % 100;
    if (rem === 0) return String(dollars);
    return dollars + '.' + (rem < 10 ? '0' + rem : String(rem));
  }

  function initEditor(root) {
    var rowsWrap = root.querySelector('[data-split-rows]');
    var statusEl = root.querySelector('[data-split-status]');
    var badgeEl  = root.querySelector('[data-split-badge]');
    var addBtn   = root.querySelector('[data-split-add]');
    var evenBtn  = root.querySelector('[data-split-even]');
    var clearBtn = root.querySelector('[data-split-clear]');
    var chips    = root.querySelectorAll('[data-split-chip]');

    var totalSelector    = root.getAttribute('data-total-input');
    var totalInput       = totalSelector ? document.querySelector(totalSelector) : null;
    var currencySelector = root.getAttribute('data-currency-select');
    var currencySelect   = currencySelector ? document.querySelector(currencySelector) : null;
    var rateSelector     = root.getAttribute('data-rate-input');
    var rateInput        = rateSelector ? document.querySelector(rateSelector) : null;
    var typeSelector     = root.getAttribute('data-type-select');
    var typeSelect       = typeSelector ? document.querySelector(typeSelector) : null;
    var fixedCentsAttr   = root.getAttribute('data-total-cents');
    var fixedCents       = fixedCentsAttr !== null ? parseInt(fixedCentsAttr, 10) : null;
    var listId           = root.getAttribute('data-datalist') || 'split-target-list';

    function isTransferType() {
      return !!(typeSelect && typeSelect.value === 'transfer');
    }

    function getTotalCents() {
      if (fixedCents !== null && !isNaN(fixedCents)) return fixedCents;
      if (!totalInput) return null;
      var foreignCents = parseCents(totalInput.value);
      if (foreignCents === null) return null;
      if (currencySelect && currencySelect.value !== 'TWD') {
        var bp = rateInput ? parseRateBasisPoints(rateInput.value) : null;
        if (bp === null) return null;
        return convertForeignToTwdCents(foreignCents, bp);
      }
      return foreignCents;
    }

    function createRow(targetVal, amountVal) {
      var row = document.createElement('div');
      row.className = 'split-row';

      var tInput = document.createElement('input');
      tInput.type = 'text';
      tInput.name = 'split_target[]';
      tInput.className = 'input split-target-in';
      tInput.maxLength = 50;
      tInput.placeholder = '對象（例如：爸）';
      tInput.setAttribute('list', listId);
      tInput.setAttribute('aria-label', '分攤對象');
      tInput.value = targetVal || '';

      var aInput = document.createElement('input');
      aInput.type = 'text';
      aInput.name = 'split_amount[]';
      aInput.className = 'input mono split-amount-in';
      aInput.setAttribute('inputmode', 'decimal');
      aInput.placeholder = '台幣金額';
      aInput.setAttribute('aria-label', '分攤台幣金額');
      aInput.value = amountVal || '';

      var rmBtn = document.createElement('button');
      rmBtn.type = 'button';
      rmBtn.className = 'btn secondary sm split-rm';
      rmBtn.setAttribute('aria-label', '移除此筆分攤');
      rmBtn.textContent = '×';
      rmBtn.addEventListener('click', function () {
        row.remove();
        updateStatus();
      });

      tInput.addEventListener('input', updateStatus);
      aInput.addEventListener('input', updateStatus);

      row.appendChild(tInput);
      row.appendChild(aInput);
      row.appendChild(rmBtn);
      rowsWrap.appendChild(row);
      return row;
    }

    function getRows() {
      return Array.prototype.slice.call(rowsWrap.querySelectorAll('.split-row'));
    }

    function setStatus(kind, text) {
      if (!statusEl) return;
      statusEl.className = 'split-status ' + kind;
      statusEl.textContent = text;
    }

    function updateChipsState(activeTargets) {
      for (var i = 0; i < chips.length; i++) {
        var name = chips[i].getAttribute('data-split-chip') || '';
        if (activeTargets[name]) {
          chips[i].classList.add('active');
        } else {
          chips[i].classList.remove('active');
        }
      }
    }

    function updateStatus() {
      var rows = getRows();
      var filledCount = 0;
      var sumCents = 0;
      var hasInvalid = false;
      var hasMissingTarget = false;
      var hasMissingAmount = false;
      var activeTargets = {};

      for (var i = 0; i < rows.length; i++) {
        var t = rows[i].querySelector('.split-target-in').value.trim();
        var a = rows[i].querySelector('.split-amount-in').value.trim();
        if (t !== '') activeTargets[t] = true;
        if (t === '' && a === '') continue;

        filledCount++;
        if (t === '') hasMissingTarget = true;
        if (a === '') {
          hasMissingAmount = true;
        } else {
          var c = parseCents(a);
          if (c === null || c <= 0) {
            hasInvalid = true;
          } else {
            sumCents += c;
          }
        }
      }

      updateChipsState(activeTargets);

      if (badgeEl) {
        if (filledCount > 0) {
          badgeEl.textContent = '已填 ' + filledCount + ' 筆';
          badgeEl.hidden = false;
        } else {
          badgeEl.textContent = '';
          badgeEl.hidden = true;
        }
      }

      if (isTransferType()) {
        if (filledCount > 0) {
          setStatus('over', '轉帳記錄不支援對象分攤，請點「清除分攤」或改選支出／收入。');
        } else {
          setStatus('idle', '轉帳記錄不需設定對象分攤。');
        }
        return;
      }

      if (filledCount === 0) {
        setStatus('idle', '未設定對象分攤（可留空直接儲存）。點選上方對象即可快速拆帳。');
        return;
      }

      var totalCents = getTotalCents();
      if (hasMissingTarget) {
        setStatus('warn', '尚有未填名稱的分攤列，請補上對象名稱。');
        return;
      }
      if (hasInvalid) {
        setStatus('over', '部分分攤金額格式不正確（須為大於 0 的數字，至多兩位小數）。');
        return;
      }
      if (hasMissingAmount) {
        if (totalCents !== null && totalCents > 0) {
          var remain = totalCents - sumCents;
          setStatus('warn', '已填 ' + formatDisplay(sumCents) + ' 元，尚餘台幣 ' + formatDisplay(remain) + ' 元未分配（可點「一鍵均分」）。');
        } else {
          setStatus('warn', '請輸入各對象台幣金額，或先填妥上方金額與匯率後點「一鍵均分」。');
        }
        return;
      }
      if (totalCents === null || totalCents <= 0) {
        setStatus('warn', '分攤合計 ' + formatDisplay(sumCents) + ' 元；請先在上方輸入正確的金額與匯率。');
        return;
      }

      var diff = totalCents - sumCents;
      if (diff === 0) {
        setStatus('ok', '✓ 分攤合計台幣 ' + formatDisplay(sumCents) + ' 元，與總金額相符。');
      } else if (diff > 0) {
        setStatus('warn', '分攤合計 ' + formatDisplay(sumCents) + ' 元，尚差 ' + formatDisplay(diff) + ' 元（台幣總額 ' + formatDisplay(totalCents) + ' 元）。');
      } else {
        setStatus('over', '分攤合計 ' + formatDisplay(sumCents) + ' 元，超出台幣總額 ' + formatDisplay(-diff) + ' 元。');
      }
    }

    var existingRows = getRows();
    for (var r = 0; r < existingRows.length; r++) {
      (function (row) {
        var tIn = row.querySelector('.split-target-in');
        var aIn = row.querySelector('.split-amount-in');
        var rm  = row.querySelector('.split-rm');
        if (tIn) tIn.addEventListener('input', updateStatus);
        if (aIn) aIn.addEventListener('input', updateStatus);
        if (rm) {
          rm.addEventListener('click', function () {
            row.remove();
            updateStatus();
          });
        }
      })(existingRows[r]);
    }

    for (var c = 0; c < chips.length; c++) {
      chips[c].addEventListener('click', function () {
        var name = this.getAttribute('data-split-chip') || '';
        if (!name) return;
        var rows = getRows();
        for (var i = 0; i < rows.length; i++) {
          var tEl = rows[i].querySelector('.split-target-in');
          if (tEl.value.trim() === name) {
            rows[i].querySelector('.split-amount-in').focus();
            return;
          }
        }
        for (var j = 0; j < rows.length; j++) {
          var tEmpty = rows[j].querySelector('.split-target-in').value.trim() === '';
          var aEmpty = rows[j].querySelector('.split-amount-in').value.trim() === '';
          if (tEmpty && aEmpty) {
            rows[j].querySelector('.split-target-in').value = name;
            updateStatus();
            return;
          }
        }
        createRow(name, '');
        updateStatus();
      });
    }

    if (addBtn) {
      addBtn.addEventListener('click', function () {
        var row = createRow('', '');
        row.querySelector('.split-target-in').focus();
        updateStatus();
      });
    }

    if (evenBtn) {
      evenBtn.addEventListener('click', function () {
        if (isTransferType()) {
          setStatus('over', '轉帳記錄不支援對象分攤。');
          return;
        }
        var totalCents = getTotalCents();
        if (totalCents === null || totalCents <= 0) {
          setStatus('warn', '請先輸入正確的金額與匯率（台幣總額需大於 0），再按「一鍵均分」。');
          if (totalInput) totalInput.focus();
          return;
        }
        var rows = getRows();
        var targets = rows.filter(function (row) {
          return row.querySelector('.split-target-in').value.trim() !== '';
        });
        if (targets.length === 0) {
          setStatus('warn', '請先點選或輸入至少一位分攤對象，再按「一鍵均分」。');
          return;
        }
        var n = targets.length;
        if (totalCents < n) {
          setStatus('over', '總金額小於對象人數的最低分攤（每人至少 0.01 元），無法均分。');
          return;
        }
        var base = Math.floor(totalCents / n);
        var rem  = totalCents % n;
        for (var i = 0; i < n; i++) {
          var share = base + (i < rem ? 1 : 0);
          targets[i].querySelector('.split-amount-in').value = formatInput(share);
        }
        updateStatus();
      });
    }

    if (clearBtn) {
      clearBtn.addEventListener('click', function () {
        rowsWrap.innerHTML = '';
        updateStatus();
      });
    }

    if (totalInput) totalInput.addEventListener('input', updateStatus);
    if (currencySelect) currencySelect.addEventListener('change', updateStatus);
    if (rateInput) rateInput.addEventListener('input', updateStatus);
    if (typeSelect) typeSelect.addEventListener('change', updateStatus);

    updateStatus();
  }

  document.addEventListener('DOMContentLoaded', function () {
    var editors = document.querySelectorAll('[data-split-editor]');
    for (var i = 0; i < editors.length; i++) {
      initEditor(editors[i]);
    }
  });
})();
