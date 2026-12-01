'use strict';

if (document.body.dataset.page === 'login') {
    const password = document.getElementById('password');
    const passwordToggle = document.getElementById('passwordToggle');
    const roleInputs = [...document.querySelectorAll('input[name="role"]')];
    const loginTitle = document.getElementById('loginTitle');
    const loginSubtitle = document.getElementById('loginSubtitle');
    const loginLabel = document.getElementById('loginLabel');
    const loginField = document.querySelector('input[name="login"]');
    const loginButton = document.querySelector('.login-button');
    const roleCopy = {
        student: {
            title: 'Scholar Monitoring Login',
            subtitle: 'Student accounts are created by the OSAS coordinator after your physical requirements are submitted and approved.',
            label: 'Registered email address',
            placeholder: 'Enter your email address',
            submit: 'Sign in to Scholar Portal'
        },
        coordinator: {
            title: 'Coordinator Login',
            subtitle: 'Review student applications, verify physical documents, and manage scholar accounts.',
            label: 'Username',
            placeholder: 'Enter your username',
            submit: 'Sign In'
        }
    };

    roleInputs.forEach(input => {
        input.addEventListener('change', () => {
            const copy = roleCopy[input.value];
            loginTitle.textContent = copy.title;
            loginSubtitle.textContent = copy.subtitle;
            loginLabel.textContent = copy.label;
            loginField.placeholder = copy.placeholder;
            loginButton.textContent = copy.submit;
        });
    });

    if (password && passwordToggle) {
        const updatePasswordToggle = () => {
            const hasPassword = password.value.length > 0;
            passwordToggle.hidden = !hasPassword;
            if (!hasPassword) {
                password.type = 'password';
                passwordToggle.textContent = 'Show';
                passwordToggle.setAttribute('aria-label', 'Show password');
                passwordToggle.classList.remove('is-visible');
            }
        };

        password.addEventListener('input', updatePasswordToggle);
        updatePasswordToggle();

        passwordToggle.addEventListener('click', () => {
            const visible = password.type === 'text';
            password.type = visible ? 'password' : 'text';
            passwordToggle.textContent = visible ? 'Show' : 'Hide';
            passwordToggle.setAttribute('aria-label', visible ? 'Show password' : 'Hide password');
            passwordToggle.classList.toggle('is-visible', !visible);
        });
    }
}

if (document.body.dataset.page === 'registration') {
    const panels = [...document.querySelectorAll('.step-panel')];
    const indicators = [...document.querySelectorAll('[data-step-indicator]')];
    const previousButton = document.getElementById('previousButton');
    const nextButton = document.getElementById('nextButton');
    const submitButton = document.getElementById('submitButton');
    let currentStep = 1;

    function showStep(step) {
        currentStep = step;
        panels.forEach(panel => {
            panel.hidden = Number(panel.dataset.step) !== step;
        });
        indicators.forEach(indicator => {
            const number = Number(indicator.dataset.stepIndicator);
            indicator.classList.toggle('active', number === step);
            indicator.classList.toggle('complete', number < step);
        });

        const totalSteps = panels.length;
        document.getElementById('stepLabel').textContent = `Step ${step} of ${totalSteps}`;
        const percent = Math.round((step / totalSteps) * 100);
        document.getElementById('progressText').textContent = `${percent}% Complete`;
        document.getElementById('progressBar').style.width = `${percent}%`;
        previousButton.hidden = step === 1;
        nextButton.hidden = step === totalSteps;
        submitButton.hidden = step !== totalSteps;
    }

    previousButton.addEventListener('click', () => showStep(Math.max(1, currentStep - 1)));
    nextButton.addEventListener('click', () => {
        const fields = [...panels[currentStep - 1].querySelectorAll('[required]')];
        for (const field of fields) {
            if (!field.reportValidity()) return;
        }
        showStep(Math.min(panels.length, currentStep + 1));
    });
    showStep(1);
}
