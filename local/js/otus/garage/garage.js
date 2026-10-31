/** Регистрирует интерфейс гаража в window.OtusGarage один раз на странице. */
(function () {
    'use strict';
    if (window.OtusGarage) return;

    /**
     * Контекст вкладки и локализованные тексты, переданные сервером.
     * @typedef {Object} GarageOptions
     * @property {number} contactId ID контакта; 0 для вкладки сделки.
     * @property {number} dealId ID сделки; 0 для вкладки контакта.
     * @property {Object<string, string>} messages Тексты интерфейса из lang.
     */

    /**
     * Автомобиль из ответа контроллера гаража.
     * @typedef {Object} GarageCar
     * @property {number} id ID автомобиля в смарт-процессе.
     * @property {string} title Название автомобиля.
     * @property {number} ownerId ID владельца-контакта.
     * @property {boolean} canEdit Разрешено ли текущему пользователю редактирование.
     * @property {string} brand Марка.
     * @property {string} model Модель.
     * @property {string} number Госномер.
     * @property {number|string|null} year Год выпуска.
     * @property {string|null} color Цвет.
     * @property {number|string|null} mileage Пробег в километрах.
     * @property {string|null} externalId Идентификатор во внешней системе.
     */

    /**
     * Создаёт HTML-элемент, помещая текст через textContent без интерпретации HTML.
     * @template {keyof HTMLElementTagNameMap} T
     * @param {T} tag Имя HTML-тега.
     * @param {string|number|null} [text] Текстовое содержимое.
     * @param {string} [className] CSS-классы через пробел.
     * @returns {HTMLElementTagNameMap[T]} Созданный элемент.
     */
    function node(tag, text, className) {
        const element = document.createElement(tag);
        if (text !== undefined && text !== null) element.textContent = String(text);
        if (className) element.className = className;
        return element;
    }

    /**
     * Создаёт кнопку с обработчиком нажатия и оформлением Битрикс.
     * @param {string} text Подпись кнопки.
     * @param {function(MouseEvent): void} action Обработчик нажатия.
     * @param {boolean} [primary=false] Выделять ли кнопку как основное действие.
     * @returns {HTMLButtonElement} Кнопка типа button.
     */
    function button(text, action, primary) {
        const element = node('button', text, primary ? 'ui-btn ui-btn-primary ui-btn-sm' : 'ui-btn ui-btn-light-border ui-btn-sm');
        element.type = 'button';
        element.addEventListener('click', action);
        return element;
    }

    /**
     * Создаёт ссылку, открываемую в новой вкладке без доступа к исходному окну.
     * @param {string} text Текст ссылки.
     * @param {string} url Адрес назначения.
     * @returns {HTMLAnchorElement} Элемент ссылки.
     */
    function link(text, url) {
        const element = node('a', text);
        element.href = url;
        element.target = '_blank';
        element.rel = 'noopener';
        return element;
    }

    /**
     * Вызывает AJAX-действие контроллера otus:garage в контексте текущей вкладки.
     * Токен сессии добавляет Битрикс; при ошибке Promise отклоняется с Error.
     * @param {GarageOptions} options Контекст контакта или сделки и тексты ошибок.
     * @param {'cars'|'history'|'save'|'link'} action Имя действия контроллера.
     * @param {Object<string, *>} [data] Параметры действия.
     * @returns {Promise<Object>} Полезные данные ответа без служебной оболочки Битрикс.
     */
    function request(options, action, data) {
        return Promise.resolve(BX.ajax.runComponentAction('otus:garage', action, {
            mode: 'ajax',
            method: 'POST',
            data: Object.assign({contactId: options.contactId, dealId: options.dealId}, data)
        })).then(result => result.data, result => {
            const errors = result && Array.isArray(result.errors) ? result.errors : [];
            const message = errors.map(error => error.message).filter(Boolean).join('; ');
            throw new Error(message || options.messages.ERROR);
        });
    }

    /**
     * Создаёт таблицу с заголовками внутри контейнера с прокруткой.
     * @param {string[]} headers Подписи столбцов в порядке отображения.
     * @returns {{wrapper: HTMLDivElement, body: HTMLTableSectionElement}} Контейнер и тело для добавления строк.
     */
    function table(headers) {
        const wrapper = node('div', null, 'otus-garage-scroll');
        const element = node('table', null, 'otus-garage-table');
        const head = node('thead');
        const row = node('tr');
        headers.forEach(text => row.append(node('th', text)));
        head.append(row);
        const body = node('tbody');
        element.append(head, body);
        wrapper.append(element);
        return {wrapper, body};
    }

    /**
     * Открывает окно Битрикс и уничтожает его при закрытии.
     * @param {string} title Заголовок окна.
     * @param {HTMLElement} content Содержимое окна.
     * @param {Object<string, string>} messages Локализованные тексты, включая CLOSE.
     * @returns {BX.PopupWindow} Открытое всплывающее окно.
     */
    function popup(title, content, messages) {
        const instance = new BX.PopupWindow('otus-garage-popup-' + Date.now(), null, {
            titleBar: title, content, closeIcon: true, closeByEsc: true,
            overlay: true, autoHide: false, width: Math.min(1100, window.innerWidth - 48),
            buttons: [new BX.PopupWindowButtonLink({text: messages.CLOSE, events: {click: function () { this.popupWindow.close(); }}})],
            events: {onPopupClose: function () { this.destroy(); }}
        });
        instance.show();
        return instance;
    }

    /**
     * Открывает историю доступных сделок автомобиля с постраничной загрузкой.
     * @param {GarageOptions} options Контекст вкладки.
     * @param {GarageCar} car Автомобиль, для которого запрошена история.
     * @returns {void}
     */
    function history(options, car) {
        const m = options.messages;
        const content = node('div', null, 'otus-garage otus-garage-modal');
        const status = node('p', m.LOADING);
        const grid = table([m.TITLE, m.CREATED, m.STAGE, m.ASSIGNED, m.AMOUNT, m.PARTS]);
        const footer = node('div', null, 'otus-garage-actions');
        content.append(status, grid.wrapper, footer);
        const dialog = popup(car.title + ' — ' + car.number, content, m);
        let closed = false;
        BX.addCustomEvent(dialog, 'onPopupClose', () => { closed = true; });
        /**
         * Добавляет страницу сделок в таблицу и выводит ошибку с возможностью повтора.
         * Ответ после закрытия окна не добавляется в таблицу.
         * @param {number} page Номер страницы, начиная с 0.
         * @returns {Promise<void>} Завершение загрузки и обработки результата.
         */
        async function load(page) {
            footer.replaceChildren();
            status.textContent = m.LOADING;
            try {
                const data = await request(options, 'history', {carId: car.id, page});
                if (closed) return;
                dialog.setTitleBar(data.title);
                data.items.forEach(deal => {
                    const row = node('tr');
                    const name = node('td'); name.append(link(deal.title, deal.url));
                    const assigned = node('td');
                    if (deal.profile) assigned.append(link(deal.assigned, deal.profile));
                    const parts = node('td');
                    if (deal.parts.length) {
                        const list = node('ul', null, 'otus-garage-parts');
                        deal.parts.forEach(part => list.append(node('li', part.name + ' × ' + part.quantity + (part.measure ? ' ' + part.measure : ''))));
                        parts.append(list);
                    } else parts.textContent = m.NO_PARTS;
                    row.append(name, node('td', deal.created), node('td', deal.stage), assigned, node('td', deal.amount), parts);
                    grid.body.append(row);
                });
                status.textContent = grid.body.children.length ? '' : m.NO_HISTORY;
                if (data.next !== null) footer.append(button(m.MORE, () => load(data.next)));
            } catch (error) {
                status.textContent = error.message;
                footer.append(button(m.MORE, () => load(page)));
            }
        }
        load(0);
    }

    /**
     * Открывает форму создания или редактирования автомобиля контакта.
     * @param {GarageOptions} options Контекст вкладки контакта.
     * @param {GarageCar|null} car Существующий автомобиль либо null для создания.
     * @param {function(): (void|Promise<void>)} reload Обновляет список после успешного сохранения.
     * @returns {void}
     */
    function edit(options, car, reload) {
        const m = options.messages;
        const form = node('form', null, 'otus-garage otus-garage-form');
        const inputs = {};
        ['brand', 'model', 'number', 'year', 'color', 'mileage', 'externalId'].forEach(key => {
            const label = node('label', m[key.toUpperCase()]);
            const input = node('input', null, 'ui-ctl-element');
            const numeric = ['year', 'mileage'].includes(key);
            input.type = numeric ? 'number' : 'text';
            input.name = key;
            input.value = car && car[key] !== null ? car[key] : (key === 'mileage' ? '0' : '');
            input.required = ['brand', 'model', 'number', 'year', 'mileage'].includes(key);
            if (numeric) {
                input.min = key === 'year' ? '1886' : '0';
                input.max = key === 'year' ? String(new Date().getFullYear() + 1) : '2147483647';
                input.step = '1';
            } else input.maxLength = 255;
            label.append(input);
            form.append(label);
            inputs[key] = input;
        });
        const status = node('p', '', 'otus-garage-status');
        status.setAttribute('role', 'status');
        const submit = button(m.SAVE, () => {}, true);
        submit.type = 'submit';
        form.append(status, submit);
        const dialog = popup(car ? m.EDIT + ': ' + car.title : m.ADD, form, m);
        form.addEventListener('submit',
        /**
         * Проверяет форму и сохраняет автомобиль, блокируя повторную отправку.
         * @param {SubmitEvent} event Событие отправки формы.
         * @returns {Promise<void>} Завершение сохранения либо вывода ошибки.
         */
        async event => {
            event.preventDefault();
            if (!form.reportValidity()) return;
            submit.disabled = true;
            status.textContent = m.LOADING;
            try {
                const values = {};
                Object.keys(inputs).forEach(key => { values[key] = inputs[key].value; });
                await request(options, 'save', {carId: car ? car.id : 0, values});
                dialog.close();
                reload();
            } catch (error) {
                status.textContent = error.message;
                submit.disabled = false;
            }
        });
    }

    window.OtusGarage = {
        /**
         * Инициализирует вкладку гаража или выбора автомобиля сделки в заданном контейнере.
         * Повторный вызов для уже инициализированного контейнера пропускается.
         * @param {string} id ID корневого HTML-элемента.
         * @param {GarageOptions} options Контекст вкладки и локализованные тексты.
         * @returns {void}
         */
        mount: function (id, options) {
            const root = document.getElementById(id);
            if (!root || root.dataset.mounted) return;
            root.dataset.mounted = 'true';
            const m = options.messages;
            const toolbar = node('div', null, 'otus-garage-actions');
            const status = node('p', m.LOADING, 'otus-garage-status');
            status.setAttribute('role', 'status');
            const grid = table([m.BRAND, m.MODEL, m.NUMBER, m.YEAR, m.COLOR, m.MILEAGE, '']);
            const footer = node('div', null, 'otus-garage-actions');
            root.append(toolbar, status, grid.wrapper, footer);
            let selected = 0;
            /**
             * Меняет привязку автомобиля к сделке и перезагружает список.
             * @param {number} carId ID автомобиля; 0 снимает привязку.
             * @returns {Promise<void>} Завершение операции либо вывода ошибки.
             */
            async function choose(carId) {
                status.textContent = m.LOADING;
                try {
                    await request(options, 'link', {carId});
                    await load(0);
                    status.textContent = m.SAVED;
                } catch (error) { status.textContent = error.message; }
            }
            /**
             * Загружает автомобили и обновляет доступные действия с учётом прав CRM.
             * @param {number} after ID последнего загруженного автомобиля; 0 обновляет список с начала.
             * @returns {Promise<void>} Завершение загрузки и отображения результата.
             */
            async function load(after) {
                footer.replaceChildren();
                status.textContent = m.LOADING;
                if (!after) grid.body.replaceChildren();
                try {
                    const data = await request(options, 'cars', {after});
                    selected = data.selected;
                    toolbar.replaceChildren();
                    if (data.canAdd) toolbar.append(button(m.ADD, () => edit(options, null, () => load(0)), true));
                    toolbar.append(link(m.DIRECTORY, '/crm/type/' + data.typeId + '/list/'));
                    if (options.dealId && selected) toolbar.append(button(m.UNLINK, () => choose(0)));
                    data.items.forEach(car => {
                        const row = node('tr', null, 'otus-garage-car');
                        row.tabIndex = 0;
                        row.setAttribute('aria-label', m.HISTORY + ': ' + car.title + ' — ' + car.number);
                        ['brand', 'model', 'number', 'year', 'color', 'mileage'].forEach(key => {
                            row.append(node('td', car[key] === null || car[key] === '' ? '—' : car[key]));
                        });
                        const actions = node('td');
                        if (options.dealId) {
                            const select = button(selected === car.id ? m.SAVED : m.LINK, event => {event.stopPropagation(); choose(car.id);}, selected !== car.id);
                            select.disabled = selected === car.id;
                            actions.append(select);
                        } else if (car.canEdit) {
                            actions.append(button(m.EDIT, event => {event.stopPropagation(); edit(options, car, () => load(0));}));
                        }
                        row.append(actions);
                        row.addEventListener('click', () => history(options, car));
                        row.addEventListener('keydown', event => {
                            if (event.target === row && (event.key === 'Enter' || event.key === ' ')) {
                                event.preventDefault(); history(options, car);
                            }
                        });
                        grid.body.append(row);
                    });
                    status.textContent = grid.body.children.length ? '' : m.EMPTY;
                    if (data.next !== null) footer.append(button(m.MORE, () => load(data.next)));
                } catch (error) {
                    status.textContent = error.message;
                    footer.append(button(m.MORE, () => load(after)));
                }
            }
            load(0);
        }
    };
})();
