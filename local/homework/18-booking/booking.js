(function () {
    'use strict';

    if (window.otus18BookingLoaded) {
        return;
    }
    window.otus18BookingLoaded = true;

    function openBooking(button) {
        if (BX.PopupWindowManager.isPopupExists('otus18-booking-popup')) {
            return;
        }
        var form = document.createElement('form');
        form.className = 'otus18-form';

        var description = document.createElement('p');
        description.textContent = button.dataset.doctorName + ' — ' + button.dataset.procedureName;
        form.appendChild(description);

        function addInput(title, type, name) {
            var label = document.createElement('label');
            label.textContent = title;
            var wrap = document.createElement('span');
            wrap.className = 'ui-ctl ui-ctl-textbox ui-ctl-w100';
            var input = document.createElement('input');
            input.className = 'ui-ctl-element';
            input.type = type;
            input.name = name;
            input.required = true;
            wrap.appendChild(input);
            label.appendChild(wrap);
            form.appendChild(label);
            return input;
        }

        var patient = addInput('ФИО пациента', 'text', 'patient');
        patient.maxLength = 200;
        var time = addInput('Время записи (' + button.dataset.timezone + ')', 'text', 'time');
        time.placeholder = BX.message('FORMAT_DATETIME');
        time.autocomplete = 'off';
        time.addEventListener('click', function () {
            BX.calendar({node: time, field: time, bTime: true, bHideTime: false});
        });

        var error = document.createElement('div');
        error.className = 'ui-alert ui-alert-danger';
        error.setAttribute('role', 'alert');
        error.hidden = true;
        form.appendChild(error);

        var submit = document.createElement('button');
        submit.type = 'submit';
        submit.className = 'ui-btn ui-btn-success';
        submit.textContent = 'Записать';
        var actions = document.createElement('div');
        actions.className = 'otus18-actions';
        actions.appendChild(submit);
        var cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'ui-btn ui-btn-primary';
        cancel.textContent = 'Закрыть';
        actions.appendChild(cancel);
        form.appendChild(actions);

        var popup = BX.PopupWindowManager.create('otus18-booking-popup', null, {
            titleBar: 'Записать клиента',
            content: form,
            width: Math.min(420, window.innerWidth - 32),
            closeIcon: true,
            closeByEsc: true,
            overlay: true,
            autoHide: false,
            events: {
                onPopupClose: function () {
                    this.destroy();
                }
            }
        });

        cancel.addEventListener('click', function () {
            popup.close();
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (submit.disabled || !form.reportValidity()) {
                return;
            }
            error.hidden = true;
            submit.disabled = true;
            submit.classList.add('ui-btn-wait');

            function fail(message) {
                error.textContent = message;
                error.hidden = false;
                submit.disabled = false;
                submit.classList.remove('ui-btn-wait');
            }

            BX.ajax({
                url: button.dataset.endpoint,
                method: 'POST',
                dataType: 'json',
                data: {
                    sessid: BX.bitrix_sessid(),
                    patient: patient.value.trim(),
                    time: time.value,
                    doctorId: button.dataset.doctorId,
                    procedureId: button.dataset.procedureId
                },
                onsuccess: function (response) {
                    if (!response || !response.success) {
                        fail(response && response.error ? response.error : 'Не удалось создать бронирование.');
                        return;
                    }
                    popup.close();
                    BX.UI.Notification.Center.notify({content: 'Бронирование №' + Number(response.id) + ' создано.'});
                },
                onfailure: function () {
                    fail('Не удалось отправить запрос. Обновите страницу или повторите попытку.');
                }
            });
        });

        popup.show();
        patient.focus();
    }

    BX.ready(function () {
        document.addEventListener('click', function (event) {
            var button = event.target instanceof Element ? event.target.closest('.otus18-procedure') : null;
            if (button) {
                event.preventDefault();
                event.stopPropagation();
                openBooking(button);
            }
        }, true);
    });
}());
