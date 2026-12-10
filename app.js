document.addEventListener('DOMContentLoaded', () => {
    const menuToggle = document.querySelector('.menu-toggle');
    const mainNav = document.querySelector('#main-nav');
    if (menuToggle && mainNav) {
        function closeMenu() {
            menuToggle.setAttribute('aria-expanded', 'false');
            menuToggle.setAttribute('aria-label', 'Abrir menu de navegação');
            mainNav.classList.remove('is-open');
        }

        menuToggle.addEventListener('click', () => {
            const isOpen = menuToggle.getAttribute('aria-expanded') === 'true';
            menuToggle.setAttribute('aria-expanded', String(!isOpen));
            menuToggle.setAttribute('aria-label', isOpen ? 'Abrir menu de navegação' : 'Fechar menu de navegação');
            mainNav.classList.toggle('is-open', !isOpen);
        });

        mainNav.querySelectorAll('a').forEach((link) => link.addEventListener('click', closeMenu));
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && menuToggle.getAttribute('aria-expanded') === 'true') {
                closeMenu();
                menuToggle.focus();
            }
        });
        window.matchMedia('(min-width: 801px)').addEventListener('change', closeMenu);
    }

    const planSelect = document.querySelector('#plan');
    document.querySelectorAll('[data-plan-select]').forEach((link) => {
        link.addEventListener('click', () => {
            if (planSelect) planSelect.value = link.dataset.planSelect;
        });
    });

    const carousel = document.querySelector('[data-carousel]');
    if (carousel) {
        const track = carousel.querySelector('.plans-track');
        const viewport = carousel.querySelector('.plans-viewport');
        const cards = Array.from(carousel.querySelectorAll('.plan-card'));
        const dotsContainer = carousel.querySelector('.carousel-dots');
        const previousButton = carousel.querySelector('.carousel-prev');
        const nextButton = carousel.querySelector('.carousel-next');
        let currentIndex = 0;
        let timer = null;

        cards.forEach((card, index) => {
            const dot = document.createElement('button');
            dot.type = 'button';
            dot.className = 'carousel-dot';
            dot.setAttribute('aria-label', `Mostrar plano ${index + 1}`);
            dot.addEventListener('click', () => showSlide(index));
            dotsContainer.appendChild(dot);
        });

        const dots = Array.from(dotsContainer.children);

        function showSlide(index) {
            currentIndex = (index + cards.length) % cards.length;
            const offset = currentIndex * viewport.clientWidth;
            track.style.transform = `translateX(-${offset}px)`;
            cards.forEach((card, cardIndex) => card.classList.toggle('is-active', cardIndex === currentIndex));
            dots.forEach((dot, dotIndex) => {
                dot.classList.toggle('is-active', dotIndex === currentIndex);
                dot.setAttribute('aria-current', dotIndex === currentIndex ? 'true' : 'false');
            });
        }

        function stopTimer() {
            if (timer) window.clearInterval(timer);
        }

        function startTimer() {
            stopTimer();
            if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                timer = window.setInterval(() => showSlide(currentIndex + 1), 5000);
            }
        }

        previousButton.addEventListener('click', () => {
            showSlide(currentIndex - 1);
            startTimer();
        });
        nextButton.addEventListener('click', () => {
            showSlide(currentIndex + 1);
            startTimer();
        });
        carousel.addEventListener('mouseenter', stopTimer);
        carousel.addEventListener('mouseleave', startTimer);
        carousel.addEventListener('focusin', stopTimer);
        carousel.addEventListener('focusout', startTimer);
        window.addEventListener('resize', () => showSlide(currentIndex));

        showSlide(0);
        startTimer();
    }

    const dateInput = document.querySelector('#date');
    const timeSelect = document.querySelector('#time');
    const hint = document.querySelector('#slot-hint');
    const serviceSelect = document.querySelector('#service');
    const serviceDescription = document.querySelector('#service-description');
    if (serviceSelect && serviceDescription) {
        serviceSelect.addEventListener('change', () => {
            serviceDescription.textContent = serviceSelect.selectedOptions[0].dataset.description || '';
        });
    }
    if (!dateInput || !timeSelect) return;

    dateInput.addEventListener('change', async () => {
        timeSelect.disabled = true;
        timeSelect.innerHTML = '<option value="">A carregar horários…</option>';
        hint.textContent = '';
        if (!dateInput.value) {
            timeSelect.innerHTML = '<option value="">Selecione primeiro uma data</option>';
            return;
        }
        try {
            const response = await fetch(`/?action=slots&date=${encodeURIComponent(dateInput.value)}`, {
                headers: { Accept: 'application/json' }
            });
            if (!response.ok) throw new Error('Não foi possível carregar os horários disponíveis.');
            const slots = await response.json();
            timeSelect.innerHTML = '';
            if (!slots.length) {
                timeSelect.innerHTML = '<option value="">Não há horários disponíveis</option>';
                hint.textContent = 'Não existem horários disponíveis para esta data. Escolha outra.';
                return;
            }
            timeSelect.add(new Option('Escolha um horário', ''));
            slots.forEach((slot) => timeSelect.add(new Option(slot.label, slot.value)));
            timeSelect.disabled = false;
        } catch {
            timeSelect.innerHTML = '<option value="">Não foi possível carregar os horários</option>';
            hint.textContent = 'Não foi possível carregar os horários. Verifique a sua ligação e tente novamente.';
        }
    });
});
