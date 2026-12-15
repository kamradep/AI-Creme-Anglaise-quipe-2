const conversation = document.querySelector('.messages');
conversation.scrollTop = conversation.scrollHeight;
const messageInput = document.querySelector('#message');
messageInput.addEventListener('input', () => {
    messageInput.style.height = 'auto';
    messageInput.style.height = Math.min(messageInput.scrollHeight, 96) + 'px';
    messageInput.style.overflowY = messageInput.scrollHeight > 96 ? 'auto' : 'hidden';
});
messageInput.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' && !event.shiftKey) {
        event.preventDefault();
        if (!sendButton.disabled) {
            messageForm.requestSubmit();
        }
    }
});
const chatWindow = document.querySelector('#chat-window');
const chatStatus = document.querySelector('#chat-status');
const openChat = document.querySelector('#open-chat');
if (chatWindow.classList.contains('is-replying')) {
    chatStatus.textContent = 'ChatMia vous répond';
    window.setTimeout(() => {
        chatWindow.classList.remove('is-replying');
        chatStatus.textContent = 'À votre écoute';
    }, 1500);
}

const messageForm = document.querySelector('#message-form');
const sendButton = document.querySelector('.send');

function showNotice(text) {
    let notice = chatWindow.querySelector('.notice');
    if (!notice) {
        notice = document.createElement('p');
        notice.className = 'notice';
        notice.setAttribute('role', 'alert');
        chatWindow.insertBefore(notice, document.querySelector('.composer'));
    }
    notice.textContent = text;
}

function clearNotice() {
    const notice = chatWindow.querySelector('.notice');
    if (notice) {
        notice.remove();
    }
}

messageForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const text = messageInput.value.trim();
    if (!text) {
        return;
    }

    clearNotice();
    const formData = new FormData(messageForm);
    formData.append('ajax', '1');

    const userBubble = document.createElement('article');
    userBubble.className = 'message user';
    userBubble.textContent = text;
    conversation.appendChild(userBubble);

    messageInput.value = '';
    messageInput.style.height = 'auto';
    messageInput.style.overflowY = 'hidden';

    chatWindow.classList.add('is-thinking');
    chatStatus.textContent = 'ChatMia réfléchit…';

    const typingIndicator = document.createElement('div');
    typingIndicator.className = 'typing-indicator';
    typingIndicator.setAttribute('role', 'status');
    typingIndicator.setAttribute('aria-label', 'ChatMia est en train de répondre');
    typingIndicator.innerHTML = '<span></span><span></span><span></span>';
    conversation.appendChild(typingIndicator);
    conversation.scrollTop = conversation.scrollHeight;
    sendButton.disabled = true;

    try {
        const response = await fetch(window.location.href, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: formData,
        });
        const rawText = await response.text();
        let data;
        try {
            data = JSON.parse(rawText);
        } catch (parseErr) {
            throw new Error('Réponse invalide du serveur (HTTP ' + response.status + ') : ' + rawText.slice(0, 120));
        }

        typingIndicator.remove();
        chatWindow.classList.remove('is-thinking');

        if (data.ok && data.reply !== null) {
            const assistantBubble = document.createElement('article');
            assistantBubble.className = 'message assistant';
            assistantBubble.textContent = data.reply;
            conversation.appendChild(assistantBubble);
            conversation.scrollTop = conversation.scrollHeight;

            chatWindow.classList.add('is-replying');
            chatStatus.textContent = 'ChatMia vous répond';
            window.setTimeout(() => {
                chatWindow.classList.remove('is-replying');
                chatStatus.textContent = 'À votre écoute';
            }, 1500);
        } else {
            chatStatus.textContent = 'À votre écoute';
            showNotice(data.error || 'Une erreur est survenue.');
        }
    } catch (err) {
        typingIndicator.remove();
        chatWindow.classList.remove('is-thinking');
        chatStatus.textContent = 'À votre écoute';
        showNotice(err && err.message ? err.message : 'Impossible de contacter le serveur.');
    } finally {
        sendButton.disabled = false;
        messageInput.focus();
    }
});

const historyPanel = document.querySelector('#history-panel');
const toggleHistory = document.querySelector('#toggle-history');
toggleHistory.addEventListener('click', () => {
    const isOpen = historyPanel.classList.toggle('is-open');
    toggleHistory.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
});

document.querySelector('#minimize-chat').addEventListener('click', () => {
    chatWindow.classList.add('is-hidden');
    openChat.classList.add('is-visible');
    openChat.setAttribute('aria-expanded', 'false');
});
openChat.addEventListener('click', () => {
    chatWindow.classList.remove('is-hidden');
    openChat.classList.remove('is-visible');
    openChat.setAttribute('aria-expanded', 'true');
});
