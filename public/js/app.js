/**
 * app.js — Scripts globaux (sidebar, thème sombre)
 */
document.addEventListener('DOMContentLoaded', () => {

  // ── Sidebar toggle (mobile) ──────────────────────────────────────────────
  const sidebarToggle  = document.getElementById('sidebarToggle');
  const sidebar        = document.getElementById('sidebar');
  const sidebarBackdrop = document.getElementById('sidebarBackdrop');

  function closeSidebar() {
    if (sidebar) sidebar.classList.remove('open');
    if (sidebarBackdrop) sidebarBackdrop.classList.remove('open');
    document.body.classList.remove('sidebar-open-lock');
  }
  function toggleSidebar() {
    if (!sidebar) return;
    const isOpen = sidebar.classList.toggle('open');
    if (sidebarBackdrop) sidebarBackdrop.classList.toggle('open', isOpen);
    document.body.classList.toggle('sidebar-open-lock', isOpen);
  }

  if (sidebarToggle) sidebarToggle.addEventListener('click', toggleSidebar);
  if (sidebarBackdrop) sidebarBackdrop.addEventListener('click', closeSidebar);

  // ── QR Code modal (accessible depuis toutes les pages, via la sidebar) ────
  const qrModal        = document.getElementById('qrModal');
  const qrModalOpenBtn = document.getElementById('qrModalOpenBtn');
  const qrModalCloseBtn = document.getElementById('qrModalCloseBtn');

  function closeQrModal() { if (qrModal) qrModal.setAttribute('hidden', ''); }
  function openQrModal()  { if (qrModal) qrModal.removeAttribute('hidden'); }

  if (qrModalOpenBtn) qrModalOpenBtn.addEventListener('click', openQrModal);
  if (qrModalCloseBtn) qrModalCloseBtn.addEventListener('click', closeQrModal);
  if (qrModal) qrModal.addEventListener('click', (e) => { if (e.target === qrModal) closeQrModal(); });

  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape') return;
    closeSidebar();
    closeQrModal();
    closeChatPanel();
  });

  // ── Thème sombre ─────────────────────────────────────────────────────────
  const themeBtn  = document.getElementById('themeToggle');
  const root      = document.documentElement;

  const saved = localStorage.getItem('theme') || 'light';
  applyTheme(saved);

  if (themeBtn) {
    themeBtn.addEventListener('click', () => {
      const next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
      applyTheme(next);
      localStorage.setItem('theme', next);
    });
  }

  function applyTheme(theme) {
    root.setAttribute('data-theme', theme);
    if (themeBtn) {
      const icon = themeBtn.querySelector('i');
      const text = themeBtn.querySelector('span');
      if (icon) icon.className = theme === 'dark' ? 'fa-solid fa-sun' : 'fa-solid fa-moon';
      if (text) text.textContent = theme === 'dark' ? 'Light mode' : 'Dark mode';
    }
  }

  // ── Chatbot (accessible depuis toutes les pages) ───────────────────────────
  const chatFabBtn        = document.getElementById('chatFabBtn');
  const chatPanel         = document.getElementById('chatPanel');
  const chatPanelCloseBtn = document.getElementById('chatPanelCloseBtn');
  const chatMessages      = document.getElementById('chatMessages');
  const chatForm          = document.getElementById('chatForm');
  const chatInput         = document.getElementById('chatInput');
  const chatSendBtn       = document.getElementById('chatSendBtn');

  function closeChatPanel() { if (chatPanel) chatPanel.classList.remove('open'); }
  function openChatPanel() {
    if (!chatPanel) return;
    chatPanel.classList.add('open');
    if (chatInput) chatInput.focus();
  }
  function toggleChatPanel() {
    if (!chatPanel) return;
    chatPanel.classList.contains('open') ? closeChatPanel() : openChatPanel();
  }

  function addChatMessage(text, who) {
    if (!chatMessages) return;
    const div = document.createElement('div');
    div.className = 'chat-msg ' + (who === 'user' ? 'chat-msg-user' : 'chat-msg-bot');
    div.textContent = text;
    chatMessages.appendChild(div);
    chatMessages.scrollTop = chatMessages.scrollHeight;
    return div;
  }

  function addChatAction(url) {
    if (!chatMessages) return;
    const a = document.createElement('a');
    a.className = 'chat-msg-action';
    a.href = url;
    const goToLabel = (chatPanel && chatPanel.dataset.goToLabel) || 'Go to this page';
    a.innerHTML = '<i class="fa-solid fa-arrow-right"></i> ' + goToLabel;
    chatMessages.appendChild(a);
    chatMessages.scrollTop = chatMessages.scrollHeight;
  }

  function addTypingIndicator() {
    if (!chatMessages) return null;
    const div = document.createElement('div');
    div.className = 'chat-msg-typing';
    div.innerHTML = '<span></span><span></span><span></span>';
    chatMessages.appendChild(div);
    chatMessages.scrollTop = chatMessages.scrollHeight;
    return div;
  }

  if (chatFabBtn) chatFabBtn.addEventListener('click', toggleChatPanel);
  if (chatPanelCloseBtn) chatPanelCloseBtn.addEventListener('click', closeChatPanel);

  if (chatForm) {
    chatForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const question = (chatInput.value || '').trim();
      if (!question) return;

      addChatMessage(question, 'user');
      chatInput.value = '';
      chatInput.disabled = true;
      chatSendBtn.disabled = true;
      const typing = addTypingIndicator();

      try {
        const res = await fetch('/api/chat', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ message: question }),
        });
        const data = await res.json();
        if (typing) typing.remove();
        addChatMessage(data.reply || '…', 'bot');
        if (data.action && data.action.type === 'navigate' && data.action.url) {
          addChatAction(data.action.url);
        }
      } catch (err) {
        if (typing) typing.remove();
        const errorLabel = (chatPanel && chatPanel.dataset.errorLabel) || 'Connection error, please try again.';
        addChatMessage(errorLabel, 'bot');
      } finally {
        chatInput.disabled = false;
        chatSendBtn.disabled = false;
        chatInput.focus();
      }
    });
  }

  // ── Auto-dismiss flash messages ───────────────────────────────────────────
  document.querySelectorAll('.alert-flash').forEach(alert => {
    setTimeout(() => {
      const bsAlert = bootstrap.Alert.getOrCreateInstance(alert);
      if (bsAlert) bsAlert.close();
    }, 5000);
  });
});

