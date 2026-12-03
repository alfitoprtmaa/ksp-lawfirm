document.addEventListener('DOMContentLoaded', function () {
    // 1. Toggle Sidebar Mobile
    const mobileMenuBtn = document.getElementById('mobileMenuBtn');
    const sidebar = document.querySelector('.sidebar');

    if (mobileMenuBtn && sidebar) {
        mobileMenuBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            sidebar.classList.toggle('active');
        });

        document.addEventListener('click', function (e) {
            if (window.innerWidth <= 768) {
                if (!sidebar.contains(e.target) && !mobileMenuBtn.contains(e.target)) {
                    sidebar.classList.remove('active');
                }
            }
        });
    }

    // 2. Modal Detail & Edit Perkara
    const modalBackdrop = document.getElementById('caseModalBackdrop');
    const closeModalBtn = document.getElementById('closeCaseModalBtn');
    const openButtons = document.querySelectorAll('.open-case-modal-btn');
    const btnAddDoc = document.getElementById('btnToggleUploadDoc');
    const uploadDocForm = document.getElementById('uploadDocumentForm');
    const docListContainer = document.getElementById('modalDocumentList');

    // Toggle form unggah dokumen saat tombol "+ Tambah Dokumen" diklik
    if (btnAddDoc && uploadDocForm) {
        btnAddDoc.addEventListener('click', function () {
            uploadDocForm.classList.toggle('hidden');
        });
    }

    // Buka modal & populate data perkara
    openButtons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            const mode = this.getAttribute('data-mode'); // 'edit' atau 'detail'
            const caseData = JSON.parse(this.getAttribute('data-case'));

            // Header Modal
            document.getElementById('modalRegNumber').textContent = caseData.registration_number || caseData.case_number;

            // Bagian 1: Data Diri Klien (dari tabel BOOKING)
            document.getElementById('modalApplicantName').textContent = caseData.applicant_name || '-';
            document.getElementById('modalNik').textContent = caseData.nik || '-';
            document.getElementById('modalPhone').textContent = caseData.phone || '-';
            document.getElementById('modalEmail').textContent = caseData.email || '-';
            document.getElementById('modalOccupation').textContent = caseData.occupation || '-';
            document.getElementById('modalBirthPlaceDate').textContent = caseData.birth_place_date || '-';
            document.getElementById('modalAddress').textContent = caseData.address || '-';

            // Bagian 2: Detail Informasi Perkara (BOOKING + PROBLEM_CATEGORY + LEGAL_FIELD)
            document.getElementById('modalCategoryName').textContent = caseData.category_name || '-';
            document.getElementById('modalLegalFieldName').textContent = caseData.legal_field_name || '-';
            document.getElementById('modalDefendant').textContent = caseData.defendant_name || '-';
            document.getElementById('modalConsultationTitle').textContent = caseData.consultation_title || '-';
            document.getElementById('modalCaseSummary').textContent = caseData.case_summary || '-';

            // Bagian 3: Dokumen Perkara Awal (BOOKING_DOCUMENT)
            const docs = caseData.documents || [];
            document.getElementById('modalDocCount').textContent = `${docs.length} Berkas Tersedia`;

            // Set action form upload sesuai booking_id / case_id
            if (uploadDocForm) {
                uploadDocForm.action = caseData.upload_url || `/customer/perkara/${caseData.booking_id}/dokumen`;
                uploadDocForm.classList.add('hidden');
                const caseIdInput = document.getElementById('uploadCaseIdInput');
                const targetTypeInput = document.getElementById('uploadTargetTypeInput');
                if (caseIdInput) caseIdInput.value = caseData.case_id || '';
                if (targetTypeInput) targetTypeInput.value = caseData.is_standalone_case ? 'case' : 'booking';
            }

            // Tampilkan catatan revisi & tombol Ajukan Ulang jika NEEDS_REVISION
            const revisionBox = document.getElementById('modalRevisionBox');
            const revisionNoteEl = document.getElementById('modalRevisionNote');
            const resubmitForm = document.getElementById('resubmitBookingForm');
            if (revisionBox) {
                if (caseData.booking_status === 'NEEDS_REVISION' && caseData.resubmit_url) {
                    if (revisionNoteEl) revisionNoteEl.textContent = caseData.revision_note || 'Silakan lengkapi dokumen dan ajukan ulang.';
                    if (resubmitForm) resubmitForm.action = caseData.resubmit_url;
                    revisionBox.classList.remove('hidden');
                } else {
                    revisionBox.classList.add('hidden');
                }
            }

            // Tampilkan tombol Lanjutkan Draft jika DRAFT
            const draftBox = document.getElementById('modalDraftBox');
            const draftLink = document.getElementById('continueDraftLink');
            if (draftBox) {
                if (caseData.booking_status === 'DRAFT' && caseData.draft_url) {
                    if (draftLink) draftLink.href = caseData.draft_url;
                    draftBox.classList.remove('hidden');
                } else {
                    draftBox.classList.add('hidden');
                }
            }

            // Atur visibilitas tombol "+ Tambah Dokumen" berdasarkan mode
            if (btnAddDoc) {
                if (mode === 'edit') {
                    btnAddDoc.classList.remove('hidden');
                } else {
                    btnAddDoc.classList.add('hidden');
                }
            }

            const esc = (v) => String(v ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');

            // Render list dokumen
            docListContainer.innerHTML = '';
            if (docs.length === 0) {
                docListContainer.innerHTML = '<p class="text-sm text-muted">Belum ada berkas yang diunggah.</p>';
            } else {
                docs.forEach(function (doc) {
                    const card = document.createElement('div');
                    card.className = 'document-card';
                    const safeUrl = esc(doc.file_url || '#');
                    card.innerHTML = `
                        <div class="doc-card-left">
                            <div class="doc-type-badge">${esc(doc.document_type || 'PDF')}</div>
                            <div>
                                <div class="doc-info-title">${esc(doc.document_name)}</div>
                                <div class="doc-info-meta">${esc((doc.document_type || 'PDF').toUpperCase())} • ${esc(doc.file_size || '-')} • Diunggah ${esc(doc.uploaded_at_formatted || '-')}</div>
                            </div>
                        </div>
                        <div class="doc-card-actions">
                            <a href="${safeUrl}" target="_blank" rel="noopener" class="doc-link-btn">
                                <i class='bx bx-show'></i> Lihat
                            </a>
                            <a href="${safeUrl}" download class="doc-link-btn">
                                <i class='bx bx-download'></i> Unduh
                            </a>
                        </div>
                    `;
                    docListContainer.appendChild(card);
                });
            }

            modalBackdrop.classList.add('show');
            modalBackdrop.setAttribute('aria-hidden', 'false');
        });
    });

    // Tutup Modal
    function closeModal() {
        modalBackdrop.classList.remove('show');
        modalBackdrop.setAttribute('aria-hidden', 'true');
        if (uploadDocForm) {
            uploadDocForm.classList.add('hidden');
        }
    }

    if (closeModalBtn) {
        closeModalBtn.addEventListener('click', closeModal);
    }

    if (modalBackdrop) {
        modalBackdrop.addEventListener('click', function (e) {
            if (e.target === modalBackdrop) {
                closeModal();
            }
        });
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modalBackdrop && modalBackdrop.classList.contains('show')) {
            closeModal();
        }
    });
});