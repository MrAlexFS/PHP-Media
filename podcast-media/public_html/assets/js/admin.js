'use strict';

/**
 * Небольшие улучшения страниц студии:
 * подтверждение опасных действий и блокировка кнопки отправки.
 */
(function () {
    document.querySelectorAll('form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            const message = form.getAttribute('data-confirm') || 'Подтвердить действие?';
            if (!window.confirm(message)) {
                event.preventDefault();
            }
        });
    });

    const uploadForm = document.getElementById('uploadForm');

    if (uploadForm) {
        const submit = document.getElementById('uploadSubmit');
        const fileInput = document.getElementById('audio');

        uploadForm.addEventListener('submit', function () {
            if (submit) {
                submit.disabled = true;
                submit.textContent = 'Загружаем...';
            }
        });

        if (fileInput) {
            fileInput.addEventListener('change', function () {
                const file = fileInput.files && fileInput.files[0];
                if (!file) return;

                const maxBytes = 50 * 1024 * 1024;

                if (file.size > maxBytes) {
                    alert('Файл больше 50 МБ. Выберите файл меньшего размера.');
                    fileInput.value = '';
                }
            });
        }
    }
})();
