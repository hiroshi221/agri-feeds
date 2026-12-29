/**
 * customer_messages.js
 * AgriFeeds Digital — Customer Chat Page
 * Vanilla JS, no dependencies.
 */

(function () {
  'use strict';

  /* ── PHP-bridge globals (set in page <script> before this file) ── */
  // window.csrfToken   – set by PHP
  // window.products    – set by PHP
  // window.inquireProduct – set by PHP

  /* ── Module state ── */
  var isSending = false;
  var pendingPhotos = [];
  var lastMsgCount = 0;
  var firstLoad = true;
  var mentionAtIdx = -1;
  var mentionSelectedIdx = -1;

  /* ── Pay / balance card registries ── */



  /* ════════════════════════════════════════
     ELEMENT REFS (resolved after DOMContentLoaded)
     ════════════════════════════════════════ */
  var area, msgInput, dropdown, photoPreviewStrip, sendBtn, scrollBotBtn, scrollBotCount, typingIndicator;

  /* ════════════════════════════════════════
     RENDER HELPERS
     ════════════════════════════════════════ */

  /** Render a date divider pill */
  function renderDateDivider(dateStr) {
    var el = document.createElement('div');
    el.className = 'cm-date-divider';
    el.innerHTML = '<span>' + escHtml(dateStr) + '</span>';
    return el;
  }

  /** True if two Date objects are on the same calendar day */
  function isSameDay(a, b) {
    return a.getFullYear() === b.getFullYear() &&
           a.getMonth()    === b.getMonth()    &&
           a.getDate()     === b.getDate();
  }

  /** Format a Date to a friendly label (Today / Yesterday / "Nov 3") */
  function friendlyDate(d) {
    var now = new Date();
    var today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    var target = new Date(d.getFullYear(), d.getMonth(), d.getDate());
    var diff = Math.round((today - target) / 86400000);
    if (diff === 0) return 'Today';
    if (diff === 1) return 'Yesterday';
    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
  }

  /** Escape HTML entities */
  function escHtml(s) {
    return String(s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  /** True if message text looks like an order-completed notification */
  function isOrderCompletedMsg(text) {
    if (!text) return false;
    var lower = text.toLowerCase();
    return (lower.includes('congratulations') || lower.includes('completed')) &&
           lower.includes('order');
  }

  /** Extract product name from an order-completed message */
  function extractOrderProduct(text) {
    var m = text.match(/for\s+(.+?)\s+(?:is now|has been)/i);
    if (m) return m[1].trim();
    // fallback: grab quoted product or first noun-phrase after "order for"
    m = text.match(/order\s+(?:for\s+)?["']?([A-Za-z0-9 &\-]+)["']?/i);
    if (m) return m[1].trim();
    return 'your product';
  }

  /** Render the compact order-completed card */
  function renderOrderCard(text) {
    var product = extractOrderProduct(text);
    var div = document.createElement('div');
    div.className = 'cm-order-card';
    div.innerHTML =
      '<div class="cm-order-card-header">' +
        '<div class="cm-order-card-icon">' +
          '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="3"><polyline points="20,6 9,17 4,12"/></svg>' +
        '</div>' +
        '<div class="cm-order-card-title">Order Completed</div>' +
      '</div>' +
      '<div class="cm-order-card-body">' +
        '<div class="cm-order-card-product">' + escHtml(product) + '</div>' +
        '<div class="cm-order-card-sub">Thank you for your order! 🌾</div>' +
        '<div class="cm-order-card-actions">' +
          '<a href="customer_orders.php" class="cm-order-card-btn cm-order-card-btn-primary">View Orders</a>' +
          '<a href="customer_shop.php" class="cm-order-card-btn cm-order-card-btn-secondary">Buy Again</a>' +
        '</div>' +
      '</div>';
    return div;
  }

  /** Format @mention text into HTML chips */
  function formatMentions(text) {
    return text.replace(/@([\w\s&.'\-]+?)(?=\s@|\s*$|[.!?,])/g, function (match, name) {
      var prods = window.products || [];
      var prod = prods.find(function (p) {
        return p.product_name.toLowerCase() === name.trim().toLowerCase();
      });
      var imgTag = '';
      if (prod && prod.img) {
        imgTag = '<img src="../' + prod.img + '" style="width:18px;height:18px;border-radius:4px;object-fit:cover;vertical-align:middle;margin-right:3px;">';
      }
      return '<span class="mention-tag" onclick="renderProductCard(\'' + name.replace(/'/g, "\\'") + '\')" title="Click to view album">' + imgTag + '@' + name + '</span>';
    });
  }

  /** Render image bubble HTML from a comma-separated paths string */
  function renderImageBubble(imgPath) {
    if (!imgPath) return '';
    return imgPath.split(',').map(function (p) {
      p = p.trim();
      if (!p) return '';
      return '<a href="../' + p + '" target="_blank" style="display:inline-block;margin:0 4px 4px 0;">' +
             '<img src="../' + p + '" style="max-width:220px;max-height:180px;border-radius:10px;object-fit:cover;cursor:pointer;" loading="lazy"></a>';
    }).join('');
  }

  function detectAndRenderMsg(m) {
    var time = new Date(m.sent_at).toLocaleString('en-US', {
      hour: 'numeric', minute: '2-digit', month: 'short', day: 'numeric'
    });

    if (m.message && (m.message.startsWith('__PAY__:') || m.message.startsWith('__BAL__:'))) {
      var legacyBubble = document.createElement('div');
      legacyBubble.className = 'cm-bubble';
      legacyBubble.textContent = 'Legacy payment message is no longer available.';
      var legacyTime = document.createElement('span');
      legacyTime.className = 'cm-bubble-time';
      legacyTime.textContent = time;
      legacyBubble.appendChild(legacyTime);
      return legacyBubble;
    }

    if (m.sender === 'admin' && m.message && isOrderCompletedMsg(m.message)) {
      var ocWrap = document.createElement('div');
      ocWrap.appendChild(renderOrderCard(m.message));
      var ocTime = document.createElement('div');
      ocTime.className = 'cm-bubble-time';
      ocTime.style.opacity = '1';
      ocTime.textContent = time;
      ocWrap.appendChild(ocTime);
      return ocWrap;
    }

    // Plain message
    var bubble = document.createElement('div');
    bubble.className = 'cm-bubble';
    var html = '';
    if (m.image) html += renderImageBubble(m.image);
    if (m.message) {
      var formatted = formatMentions(m.message).replace(/\n/g, '<br>');
      // Rate product link
      formatted = formatted.replace(/customer_orders\.php\?rate=(\d+)/g, function (match, ordId) {
        return '<br><a href="customer_orders.php?rate=' + ordId + '" class="cm-rate-link">⭐ Rate Product</a>';
      });
      html += formatted;
    }
    html += '<span class="cm-bubble-time">' + time + '</span>';
    bubble.innerHTML = html;
    return bubble;
  }

  /* ════════════════════════════════════════
     SKELETON LOADER
     ════════════════════════════════════════ */
  function showSkeleton() {
    var skeletons = [
      { right: false, width: '55%' },
      { right: true,  width: '40%' },
      { right: false, width: '65%' },
      { right: true,  width: '48%' },
    ];
    var wrap = document.createElement('div');
    wrap.className = 'cm-skeleton-wrap';
    wrap.id = 'cmSkeletonWrap';
    skeletons.forEach(function (s) {
      var row = document.createElement('div');
      row.className = 'cm-skeleton-row' + (s.right ? ' cm-sk-right' : '');
      if (!s.right) {
        var av = document.createElement('div');
        av.className = 'cm-skeleton-avatar';
        row.appendChild(av);
      }
      var bub = document.createElement('div');
      bub.className = 'cm-skeleton-bubble';
      bub.style.width = s.width;
      row.appendChild(bub);
      wrap.appendChild(row);
    });
    area.innerHTML = '';
    area.appendChild(wrap);
  }

  /* ════════════════════════════════════════
     EMPTY STATE
     ════════════════════════════════════════ */
  function showEmptyState() {
    var el = document.createElement('div');
    el.className = 'cm-empty-state';
    el.id = 'noMessages';
    el.innerHTML =
      '<div class="cm-empty-icon">🌾</div>' +
      '<div class="cm-empty-title">Start a conversation</div>' +
      '<div class="cm-empty-sub">Ask us about products, orders, or delivery</div>' +
      '<div class="cm-quick-replies">' +
        '<button class="cm-quick-reply-chip" onclick="quickReply(\'Where is my order?\')">Where is my order?</button>' +
        '<button class="cm-quick-reply-chip" onclick="quickReply(\'Product inquiry\')">Product inquiry</button>' +
        '<button class="cm-quick-reply-chip" onclick="quickReply(\'Delivery question\')">Delivery question</button>' +
      '</div>';
    area.innerHTML = '';
    area.appendChild(el);
  }

  window.quickReply = function (text) {
    msgInput.value = text;
    msgInput.focus();
    updateSendBtn();
    autoGrow();
  };

  /* ════════════════════════════════════════
     SCROLL HELPERS
     ════════════════════════════════════════ */
  function isNearBottom(threshold) {
    threshold = threshold || 100;
    return area.scrollHeight - area.scrollTop - area.clientHeight < threshold;
  }

  function scrollToBottom() {
    area.scrollTop = area.scrollHeight;
    hideScrollBtn();
  }

  window.scrollToBottom = scrollToBottom;

  function updateScrollBtn() {
    if (!scrollBotBtn) return;
    var farUp = !isNearBottom(80);
    scrollBotBtn.style.display = farUp ? 'flex' : 'none';
  }

  function hideScrollBtn() {
    if (scrollBotBtn) scrollBotBtn.style.display = 'none';
  }

  /* ════════════════════════════════════════
     TYPING INDICATOR
     ════════════════════════════════════════ */
  function showTypingIndicator() {
    if (typingIndicator) typingIndicator.style.display = 'flex';
  }

  function hideTypingIndicator() {
    if (typingIndicator) typingIndicator.style.display = 'none';
  }

  window.showTypingIndicator = showTypingIndicator;
  window.hideTypingIndicator = hideTypingIndicator;

  /* ════════════════════════════════════════
     UNREAD MARKER
     ════════════════════════════════════════ */
  function insertUnreadMarker(beforeEl, count) {
    var marker = document.createElement('div');
    marker.className = 'cm-unread-marker';
    marker.id = 'cmUnreadMarker';
    marker.innerHTML = '<span>↓ ' + count + ' new message' + (count !== 1 ? 's' : '') + '</span>';
    marker.addEventListener('click', function () {
      beforeEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
      marker.remove();
    });
    area.insertBefore(marker, beforeEl);
  }

  /* ════════════════════════════════════════
     fetchMessages
     ════════════════════════════════════════ */
  function fetchMessages() {
    if (isSending) return;
    var fd = new FormData();
    fd.append('csrf_token', window.csrfToken);
    fd.append('action', 'fetch_messages');
    fetch('customer_messages.php', { method: 'POST', body: fd })
      .then(function (r) { return r.json(); })
      .then(function (msgs) {
        var wasNearBottom = isNearBottom(100);
        var prevCount = lastMsgCount;

        // Reset card registries before re-render



        if (!msgs || msgs.length === 0) {
          showEmptyState();
          lastMsgCount = 0;
          firstLoad = false;
          return;
        }

        // Remove skeleton / empty state
        if (firstLoad) {
          area.innerHTML = '';
        }

        var newMsgCount = msgs.length - prevCount;
        var hadNewMsgs = !firstLoad && newMsgCount > 0;
        var newMsgFirstEl = null;

        // If count unchanged and not first load, just re-render in-place (card states may change)
        // Always rebuild for simplicity; protect scroll position if user scrolled up
        area.innerHTML = '';

        var lastDate = null;
        var lastSender = null;

        msgs.forEach(function (m, i) {
          var sentAt = new Date(m.sent_at);

          // Date divider
          if (!lastDate || !isSameDay(lastDate, sentAt)) {
            area.appendChild(renderDateDivider(friendlyDate(sentAt)));
            lastDate = sentAt;
            lastSender = null; // force avatar/gap on date break
          }


          var isOrderComp = m.sender === 'admin' && m.message && isOrderCompletedMsg(m.message);
          var isCard = isOrderComp;

          // Build wrapper
          var msgEl = document.createElement('div');
          var grouped = !isCard && lastSender === m.sender;
          msgEl.className = 'cm-msg cm-msg-' + m.sender + (grouped ? ' cm-grouped' : ' cm-msg-gap');

          // Track first new message element for unread marker
          if (hadNewMsgs && i === prevCount && !newMsgFirstEl) {
            newMsgFirstEl = msgEl;
          }

          // Admin avatar
          if (m.sender === 'admin' && !isCard) {
            var avEl = document.createElement('div');
            avEl.className = 'cm-avatar' + (grouped ? ' cm-avatar-hidden' : '');
            avEl.textContent = '🌾';
            msgEl.appendChild(avEl);
          }

          // Content
          var contentEl = detectAndRenderMsg(m);
          msgEl.appendChild(contentEl);

          area.appendChild(msgEl);

          // Status line for customer messages
          if (m.sender === 'customer' && !isCard) {
            var statusEl = document.createElement('div');
            statusEl.className = 'cm-status-line';
            statusEl.textContent = '✓✓ Delivered';
            area.appendChild(statusEl);
          }

          lastSender = isCard ? null : m.sender;
        });

        lastMsgCount = msgs.length;

        // Insert unread marker
        if (hadNewMsgs && newMsgFirstEl) {
          var existingMarker = area.querySelector('#cmUnreadMarker');
          if (existingMarker) existingMarker.remove();
          insertUnreadMarker(newMsgFirstEl, newMsgCount);
        }

        // Scroll behaviour
        if (firstLoad || wasNearBottom) {
          scrollToBottom();
        }

        firstLoad = false;
      })
      .catch(function () { firstLoad = false; });
  }

  /* ════════════════════════════════════════
     sendMessage
     ════════════════════════════════════════ */
  function sendMessage() {
    var msg = msgInput.value.trim();
    if (!msg && pendingPhotos.length === 0) return;
    if (isSending) return;

    msgInput.value = '';
    autoGrow();
    dropdown.style.display = 'none';
    isSending = true;
    updateSendBtn();

    // Optimistic bubble
    var noMsg = document.getElementById('noMessages');
    if (noMsg) noMsg.remove();

    var optEl = document.createElement('div');
    optEl.className = 'cm-msg cm-msg-customer cm-msg-gap';
    var optBubble = document.createElement('div');
    optBubble.className = 'cm-bubble';
    var optHtml = '';
    if (pendingPhotos.length > 0) {
      pendingPhotos.forEach(function (f) {
        var localUrl = URL.createObjectURL(f);
        optHtml += '<a href="' + localUrl + '" target="_blank" style="display:inline-block;margin:0 4px 4px 0;">' +
                   '<img src="' + localUrl + '" style="max-width:220px;max-height:180px;border-radius:10px;object-fit:cover;cursor:pointer;" loading="lazy"></a>';
      });
    }
    if (msg) optHtml += formatMentions(msg).replace(/\n/g, '<br>');
    var now = new Date().toLocaleString('en-US', { hour: 'numeric', minute: '2-digit', month: 'short', day: 'numeric' });
    optHtml += '<span class="cm-bubble-time" style="opacity:1;">' + now + '</span>';
    optBubble.innerHTML = optHtml;
    optEl.appendChild(optBubble);
    area.appendChild(optEl);

    var statusEl = document.createElement('div');
    statusEl.className = 'cm-status-line';
    statusEl.textContent = '✓ Sent';
    area.appendChild(statusEl);
    scrollToBottom();

    // Set send button to loading
    setSendLoading(true);

    var fd = new FormData();
    fd.append('csrf_token', window.csrfToken);
    fd.append('action', 'send_message');
    fd.append('message', msg);
    pendingPhotos.forEach(function (f) { fd.append('photos[]', f); });
    clearPhotoPreview();

    fetch('customer_messages.php', { method: 'POST', body: fd })
      .then(function (r) { return r.json(); })
      .then(function () {
        isSending = false;
        setSendLoading(false);
        updateSendBtn();
        msgInput.focus();
        showToast('Message Sent', 'Your message has been sent.', 'success');
        statusEl.textContent = '✓✓ Delivered';
      })
      .catch(function () {
        isSending = false;
        setSendLoading(false);
        updateSendBtn();
        msgInput.focus();
        showToast('Error', 'Failed to send message.', 'error');
      });
  }

  /* ════════════════════════════════════════
     SEND BUTTON HELPERS
     ════════════════════════════════════════ */
  function setSendLoading(on) {
    if (!sendBtn) return;
    if (on) {
      sendBtn.innerHTML = '<div class="cm-spinner"></div>';
      sendBtn.disabled = true;
    } else {
      sendBtn.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>';
    }
  }

  function updateSendBtn() {
    if (!sendBtn || !msgInput) return;
    var empty = msgInput.value.trim() === '' && pendingPhotos.length === 0;
    sendBtn.disabled = empty;
  }

  window.updateSendBtn = updateSendBtn;

  /* ════════════════════════════════════════
     TEXTAREA AUTO-GROW
     ════════════════════════════════════════ */
  function autoGrow() {
    if (!msgInput) return;
    msgInput.style.height = 'auto';
    var maxH = 96; // ~4 rows
    msgInput.style.height = Math.min(msgInput.scrollHeight, maxH) + 'px';
  }

  /* ════════════════════════════════════════
     PHOTO PREVIEW
     ════════════════════════════════════════ */
  function renderPhotoPreview() {
    var strip = document.getElementById('photoPreviewStrip');
    if (!strip) return;
    if (pendingPhotos.length === 0) {
      strip.style.display = 'none';
      strip.innerHTML = '';
      return;
    }
    strip.style.display = 'flex';
    strip.innerHTML = pendingPhotos.map(function (f, i) {
      var url = URL.createObjectURL(f);
      return '<div class="cm-photo-thumb-wrap">' +
        '<img src="' + url + '" alt="">' +
        '<span class="cm-photo-thumb-name">' + escHtml(f.name) + '</span>' +
        '<button type="button" class="cm-photo-thumb-rm" aria-label="Remove photo" onclick="removePhoto(' + i + ')">×</button>' +
        '</div>';
    }).join('') +
    '<button type="button" class="cm-photo-clear-btn" onclick="clearPhotoPreview()">Clear all</button>';
  }

  function previewMsgPhoto(input) {
    if (input.files && input.files.length > 0) {
      for (var i = 0; i < input.files.length; i++) {
        pendingPhotos.push(input.files[i]);
      }
      renderPhotoPreview();
      updateSendBtn();
    }
  }

  function removePhoto(idx) {
    pendingPhotos.splice(idx, 1);
    renderPhotoPreview();
    updateSendBtn();
    if (pendingPhotos.length === 0) document.getElementById('photoInput').value = '';
  }

  function clearPhotoPreview() {
    pendingPhotos = [];
    var pi = document.getElementById('photoInput');
    if (pi) pi.value = '';
    var strip = document.getElementById('photoPreviewStrip');
    if (strip) { strip.style.display = 'none'; strip.innerHTML = ''; }
    updateSendBtn();
  }

  /* Expose photo functions globally (called from onclick attrs) */
  window.previewMsgPhoto = previewMsgPhoto;
  window.removePhoto     = removePhoto;
  window.clearPhotoPreview = clearPhotoPreview;

  /* ════════════════════════════════════════
     @MENTION DROPDOWN
     ════════════════════════════════════════ */
  function showDropdown(items, atIdx) {
    if (!dropdown) return;
    mentionAtIdx = atIdx;
    dropdown.innerHTML = '';
    items.forEach(function (p, i) {
      var item = document.createElement('div');
      item.className = 'cm-mention-item';
      item.dataset.idx = i;
      var imgHtml = p.img
        ? '<img class="cm-mention-thumb" src="../' + p.img + '" alt="">'
        : '<div class="cm-mention-thumb-placeholder">📦</div>';
      item.innerHTML = imgHtml +
        '<div class="cm-mention-name"><span class="cm-mention-at">@</span>' + escHtml(p.product_name) + '</div>';
      item.addEventListener('click', function () {
        insertMention(p.product_name, atIdx);
      });
      dropdown.appendChild(item);
    });
    mentionSelectedIdx = -1;
    dropdown.style.display = items.length ? 'block' : 'none';
  }

  function insertMention(productName, atIdx) {
    msgInput.value = msgInput.value.substring(0, atIdx) + '@' + productName + ' ';
    dropdown.style.display = 'none';
    mentionSelectedIdx = -1;
    msgInput.focus();
    updateSendBtn();
    autoGrow();
  }

  function triggerMention() {
    var val = msgInput.value;
    if (!val.endsWith('@')) {
      msgInput.value = val + '@';
    }
    var atIdx = msgInput.value.lastIndexOf('@');
    var prods = window.products || [];
    showDropdown(prods, atIdx);
    msgInput.focus();
  }

  window.showDropdown  = showDropdown;
  window.triggerMention = triggerMention;

  /* ════════════════════════════════════════
     PAYMENT FLOW FUNCTIONS
     ════════════════════════════════════════ */

  /* ── Product album popup ── */
  function renderProductCard(productName) {
    var prods = window.products || [];
    var prod  = prods.find(function (p) { return p.product_name.toLowerCase() === productName.trim().toLowerCase(); });
    if (!prod) return;
    var fd = new FormData();
    fd.append('csrf_token', window.csrfToken);
    fd.append('action', 'get_product_album');
    fd.append('product_id', prod.product_id);
    fetch('customer_messages.php', { method: 'POST', body: fd })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data.product) return;
        var overlay = document.createElement('div');
        overlay.id = 'albumOverlay';
        overlay.style.cssText = 'position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.7);z-index:1100;display:flex;align-items:center;justify-content:center;backdrop-filter:blur(3px);';
        overlay.onclick = function (e) { if (e.target === overlay) overlay.remove(); };
        var h = '<div style="background:#fff;border:1px solid #EAECF0;border-radius:16px;padding:1.5rem;width:90%;max-width:550px;max-height:80vh;overflow-y:auto;position:relative;">';
        h += '<button onclick="this.closest(\'[id=albumOverlay]\').remove()" style="position:absolute;top:0.8rem;right:1rem;background:none;border:none;font-size:1.3rem;color:#6B7280;cursor:pointer;">&times;</button>';
        h += '<div style="display:flex;align-items:center;gap:0.8rem;margin-bottom:0.5rem;">';
        if (data.product.img) h += '<img src="../' + data.product.img + '" style="width:50px;height:50px;border-radius:10px;object-fit:cover;">';
        h += '<div><h3 style="font-size:1.1rem;font-weight:700;color:#111827;margin:0 0 2px;">' + escHtml(data.product.product_name) + '</h3>';
        h += '<span style="font-size:0.75rem;color:#6B7280;">' + data.variants.length + ' variant' + (data.variants.length !== 1 ? 's' : '') + ' &mdash; Click a photo to add to chat</span></div></div>';
        if (data.variants.length > 0) {
          h += '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:0.8rem;margin-top:0.8rem;">';
          data.variants.forEach(function (v) {
            var safeImg  = (v.image || '').replace(/'/g, "\\'");
            var safeName = (v.variant_name || '').replace(/'/g, "\\'");
            h += '<div style="background:#F7F8FA;border:1px solid #EAECF0;border-radius:12px;overflow:hidden;cursor:pointer;transition:all 0.2s;" ' +
              'onmouseover="this.style.borderColor=\'#F26A2E\';this.style.transform=\'translateY(-2px)\';this.style.boxShadow=\'0 4px 12px rgba(242,106,46,0.2)\'" ' +
              'onmouseout="this.style.borderColor=\'#EAECF0\';this.style.transform=\'none\';this.style.boxShadow=\'none\'" ' +
              'onclick="sendAlbumPhoto(\'' + safeImg + '\', \'' + safeName + '\')">';
            if (v.image) h += '<img src="../' + v.image + '" style="width:100%;height:110px;object-fit:cover;">';
            else         h += '<div style="width:100%;height:110px;background:#F3F4F6;display:flex;align-items:center;justify-content:center;color:#9CA3AF;font-size:0.75rem;">No image</div>';
            h += '<div style="padding:0.5rem;"><div style="font-size:0.78rem;font-weight:600;color:#111827;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + escHtml(v.variant_name) + '</div>';
            if (v.size) h += '<div style="font-size:0.68rem;color:#6B7280;">' + escHtml(v.size) + '</div>';
            h += '<div style="margin-top:0.4rem;display:flex;align-items:center;gap:4px;color:#F26A2E;font-size:0.72rem;font-weight:600;"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14"/><path d="M5 12h14"/></svg> Add to Chat</div>';
            h += '</div></div>';
          });
          h += '</div>';
        } else {
          h += '<p style="text-align:center;color:#6B7280;font-size:0.85rem;padding:1rem 0;">No album variants for this product.</p>';
        }
        h += '</div>';
        overlay.innerHTML = h;
        document.body.appendChild(overlay);
      });
  }

  function sendAlbumPhoto(imagePath, variantName) {
    if (!imagePath) return;
    var overlay = document.getElementById('albumOverlay');
    if (overlay) overlay.remove();
    fetch('../' + imagePath)
      .then(function (r) { return r.blob(); })
      .then(function (blob) {
        var ext   = imagePath.split('.').pop();
        var fname = (variantName || 'album_photo') + '.' + ext;
        var file  = new File([blob], fname, { type: blob.type });
        pendingPhotos.push(file);
        renderPhotoPreview();
        updateSendBtn();
        showToast('Photo Added', 'Album photo added to input. Press Send when ready.', 'success');
      })
      .catch(function () { showToast('Error', 'Failed to load photo.', 'error'); });
  }

  /* ════════════════════════════════════════
     EXPOSE ALL GLOBAL FUNCTIONS
     ════════════════════════════════════════ */










  window.renderProductCard   = renderProductCard;
  window.sendAlbumPhoto      = sendAlbumPhoto;
  window.renderImageBubble   = renderImageBubble;
  window.formatMentions      = formatMentions;
  window.fetchMessages       = fetchMessages;
  window.sendMessage         = sendMessage;



  /* Fallback showToast in case sidebar.php hasn't defined it yet */
  if (typeof window.showToast !== 'function') {
    window.showToast = function (title, message, type) {
      console.info('[Toast] ' + type.toUpperCase() + ': ' + title + ' — ' + message);
    };
  }

  /* ════════════════════════════════════════
     INIT (after DOM ready)
     ════════════════════════════════════════ */
  document.addEventListener('DOMContentLoaded', function () {
    area            = document.getElementById('messagesArea');
    msgInput        = document.getElementById('msgInput');
    dropdown        = document.getElementById('mentionDropdown');
    photoPreviewStrip = document.getElementById('photoPreviewStrip');
    sendBtn         = document.getElementById('sendBtn');
    scrollBotBtn    = document.getElementById('scrollBotBtn');
    scrollBotCount  = document.getElementById('scrollBotCount');
    typingIndicator = document.getElementById('typingIndicator');

    /* Show skeleton immediately */
    showSkeleton();

    /* Auto-grow textarea */
    msgInput.addEventListener('input', function () {
      autoGrow();
      updateSendBtn();
      handleMentionInput();
    });

    /* Send on Enter (not Shift+Enter) */
    msgInput.addEventListener('keydown', function (e) {
      if (dropdown.style.display !== 'none') {
        var items = dropdown.querySelectorAll('.cm-mention-item');
        if (e.key === 'ArrowDown') {
          e.preventDefault();
          mentionSelectedIdx = Math.min(mentionSelectedIdx + 1, items.length - 1);
          highlightMentionItem(items);
          return;
        }
        if (e.key === 'ArrowUp') {
          e.preventDefault();
          mentionSelectedIdx = Math.max(mentionSelectedIdx - 1, 0);
          highlightMentionItem(items);
          return;
        }
        if (e.key === 'Enter' && mentionSelectedIdx >= 0) {
          e.preventDefault();
          items[mentionSelectedIdx].click();
          return;
        }
        if (e.key === 'Escape') {
          dropdown.style.display = 'none';
          return;
        }
      }
      if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendMessage();
      }
    });

    /* Close dropdown on outside click */
    document.addEventListener('click', function (e) {
      if (!dropdown.contains(e.target) && e.target !== msgInput) {
        dropdown.style.display = 'none';
      }
    });

    /* Scroll watcher */
    area.addEventListener('scroll', function () {
      updateScrollBtn();
    });

    /* Initial send btn state */
    updateSendBtn();

    /* Handle ?inquire= param */
    if (window.inquireProduct) {
      msgInput.value = 'Hi, I would like to ask about @' + window.inquireProduct + '. Could you share the current price and availability?';
      msgInput.focus();
      updateSendBtn();
      autoGrow();
    }

    /* Initial fetch, then poll */
    fetchMessages();
    setInterval(fetchMessages, 5000);
  });

  /* ── Mention input handler ── */
  function handleMentionInput() {
    var val   = msgInput.value;
    var atIdx = val.lastIndexOf('@');
    if (atIdx === -1) { dropdown.style.display = 'none'; return; }
    var afterAt = val.substring(atIdx + 1);
    // Only trigger if @ is part of the last word (no space after @)
    if (afterAt.includes(' ') && afterAt.trim() !== '') {
      // Check the last "word"
      var lastWord = val.substring(val.lastIndexOf(' ') + 1);
      if (!lastWord.startsWith('@')) { dropdown.style.display = 'none'; return; }
    }
    var query = afterAt.toLowerCase();
    var prods = window.products || [];
    var matches = prods.filter(function (p) {
      return p.product_name.toLowerCase().includes(query);
    });
    if (matches.length === 0 && query.length === 0 && val.charAt(val.length - 1) !== '@') {
      dropdown.style.display = 'none';
      return;
    }
    if (matches.length === 0 && query.length > 0) {
      dropdown.style.display = 'none';
      return;
    }
    showDropdown(query.length === 0 ? prods : matches, atIdx);
  }

  function highlightMentionItem(items) {
    items.forEach(function (el, i) {
      el.classList.toggle('cm-mention-active', i === mentionSelectedIdx);
    });
    if (items[mentionSelectedIdx]) {
      items[mentionSelectedIdx].scrollIntoView({ block: 'nearest' });
    }
  }

})();
