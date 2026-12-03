/* Public Booking / Initial Consultation Modal Handler -> POST /consultations */
(function () {
    'use strict';

    function initPublicConsultationModal() {
        var modal = document.getElementById('bookingModal');
        var bkSend = document.getElementById('bkSend');
        if (!modal || !bkSend || bkSend.dataset.apiBound === '1') {
            return;
        }
        bkSend.dataset.apiBound = '1';

        var endpoint = document.body.dataset.consultationUrl || '/consultations';
        var csrfMeta = document.querySelector('meta[name="csrf-token"]');
        var csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';

        function showError(msg) {
            var err = document.getElementById('bkErr');
            if (err) {
                err.textContent = msg;
                err.hidden = false;
            }
        }

        function hideError() {
            var err = document.getElementById('bkErr');
            if (err) {
                err.hidden = true;
            }
        }

        function closeModal() {
            modal.hidden = true;
            document.body.style.overflow = '';
        }

        // Replace existing inline click listeners cleanly by cloning button node
        var freshBtn = bkSend.cloneNode(true);
        bkSend.parentNode.replaceChild(freshBtn, bkSend);
        freshBtn.dataset.apiBound = '1';

        freshBtn.addEventListener('click', function () {
            var nameInput = document.getElementById('bkName');
            var contactInput = document.getElementById('bkContact');
            var topicInput = document.getElementById('bkTopic');
            var dateInput = document.getElementById('bkDate');
            var msgInput = document.getElementById('bkMsg');

            var name = nameInput ? nameInput.value.trim() : '';
            var contact = contactInput ? contactInput.value.trim() : '';
            var topic = topicInput ? topicInput.value.trim() : 'Konsultasi Hukum';
            var dateVal = dateInput ? dateInput.value.trim() : '';
            var msg = msgInput ? msgInput.value.trim() : '';

            if (name.length < 3) {
                showError('Nama lengkap wajib diisi (minimal 3 karakter).');
                if (nameInput) nameInput.focus();
                return;
            }
            if (contact.length < 5) {
                showError('Nomor WhatsApp atau email wajib diisi.');
                if (contactInput) contactInput.focus();
                return;
            }
            if (msg.length < 10) {
                showError('Ringkasan masalah wajib diisi (minimal 10 karakter).');
                if (msgInput) msgInput.focus();
                return;
            }

            hideError();
            var originalLabel = freshBtn.textContent;
            freshBtn.disabled = true;
            freshBtn.textContent = 'Mengirim...';

            var payload = {
                name: name,
                email_or_phone: contact,
                title: topic || 'Konsultasi Hukum',
                message: msg
            };
            if (dateVal) {
                payload.scheduled_date = dateVal;
            }

            fetch(endpoint, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify(payload)
            })
            .then(function (res) {
                return res.json().then(function (json) {
                    return { ok: res.ok, json: json };
                });
            })
            .then(function (result) {
                if (!result.ok || !result.json || result.json.success === false) {
                    var errMsg = (result.json && result.json.message) ? result.json.message : 'Gagal mengirim konsultasi. Silakan periksa kembali data Anda.';
                    showError(errMsg);
                    return;
                }

                var redirectUrl = result.json.data && result.json.data.whatsapp_redirect_url;
                if (!redirectUrl) {
                    var waNumber = document.body.dataset.whatsapp || '';
                    var fallbackText = 'Halo, saya ' + name + ' (' + contact + '). Topik: ' + topic + '. ' + msg;
                    redirectUrl = 'https://wa.me/' + waNumber + '?text=' + encodeURIComponent(fallbackText);
                }

                window.open(redirectUrl, '_blank', 'noopener');
                if (nameInput) nameInput.value = '';
                if (contactInput) contactInput.value = '';
                if (msgInput) msgInput.value = '';
                closeModal();
            })
            .catch(function () {
                showError('Gagal terhubung ke server. Silakan coba beberapa saat lagi.');
            })
            .finally(function () {
                freshBtn.disabled = false;
                freshBtn.textContent = originalLabel;
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPublicConsultationModal);
    } else {
        initPublicConsultationModal();
    }
})();
