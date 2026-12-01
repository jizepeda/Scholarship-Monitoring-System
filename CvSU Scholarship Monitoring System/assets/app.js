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
    const accountLink = document.getElementById('accountLink');
    const forgotPasswordLink = document.getElementById('forgotPasswordLink');
    const roleCopy = {
        student: {
            title: 'Student Login',
            subtitle: 'Sign in to apply for scholarships and track your portal updates.',
            label: 'Username',
            placeholder: 'Enter your username',
            submit: 'Sign in to Scholar Portal'
        },
        coordinator: {
            title: 'Coordinator Login',
            subtitle: 'Review student applications, verify uploaded documents, and manage scholar accounts.',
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
            accountLink.hidden = input.value === 'coordinator';
            forgotPasswordLink.hidden = input.value === 'coordinator';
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
    const shell = document.querySelector('[data-registration-shell]');
    const firstName = document.getElementById('registrationFirstName');
    const studentNo = document.getElementById('registrationStudentNo');
    const username = document.getElementById('registrationUsername');
    const passwordInput = document.getElementById('registrationPassword');
    const confirmPassword = document.getElementById('registrationConfirmPassword');
    let currentStep = Number(shell.dataset.initialStep) || 1;

    function updateUsername() {
        const safeFirstName = firstName.value.replace(/[^A-Za-z0-9]/g, '').toLowerCase();
        username.value = `${studentNo.value.trim()}${safeFirstName}`;
    }

    function validatePasswordMatch() {
        confirmPassword.setCustomValidity(
            confirmPassword.value && confirmPassword.value !== passwordInput.value
                ? 'The passwords do not match.'
                : ''
        );
    }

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
    firstName.addEventListener('input', updateUsername);
    studentNo.addEventListener('input', updateUsername);
    passwordInput.addEventListener('input', validatePasswordMatch);
    confirmPassword.addEventListener('input', validatePasswordMatch);
    updateUsername();
    showStep(Math.min(panels.length, Math.max(1, currentStep)));
}
