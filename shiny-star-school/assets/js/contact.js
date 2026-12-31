(function() {
    // ---------- CAPTCHA generation ----------
    let currentCaptchaAnswer = 0;       // stores the correct numeric answer
    let currentCaptchaToken = '';       // token sent to server for server-side validation

    // Generate two random numbers between 1 and 10 (inclusive)
    function generateCaptcha() {
        const num1 = Math.floor(Math.random() * 10) + 1;
        const num2 = Math.floor(Math.random() * 10) + 1;
        const op = Math.random() < 0.5 ? '+' : '-';
        let answer, questionText;

        if (op === '+') {
            answer = num1 + num2;
            questionText = `${num1} + ${num2}`;
        } else {
            const bigger = Math.max(num1, num2);
            const smaller = Math.min(num1, num2);
            answer = bigger - smaller;
            questionText = `${bigger} − ${smaller}`;
        }

        currentCaptchaAnswer = answer;

        // Ask the server to create a signed token for this answer.
        // The server stores the answer in a session; we never expose it to JS.
        fetch('send-email.php?action=captcha', {
            method: 'GET',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(res => res.json())
        .then(data => {
            if (data && data.token) {
                currentCaptchaToken = data.token;
                document.getElementById('captchaQuestion').textContent = data.question;
            } else {
                // fallback to client-generated question
                currentCaptchaToken = '';
                document.getElementById('captchaQuestion').textContent = questionText;
            }
        })
        .catch(() => {
            currentCaptchaToken = '';
            document.getElementById('captchaQuestion').textContent = questionText;
        });

        const answerField = document.getElementById('captchaAnswer');
        if (answerField) answerField.value = '';
    }

    // Initial CAPTCHA
    generateCaptcha();

    // Refresh button handler
    document.getElementById('refreshCaptcha').addEventListener('click', function(e) {
        e.preventDefault();
        generateCaptcha();
    });

    // ---------- Form submission with AJAX ----------
    const form = document.getElementById('contactForm');
    const submitBtn = document.getElementById('submitBtn');
    const statusDiv = document.getElementById('statusMessage');
    const spinner = document.createElement('span');
    spinner.className = 'spinner';

    function showStatus(message, isSuccess) {
        statusDiv.textContent = message;
        statusDiv.className = 'status-message ' + (isSuccess ? 'status-success' : 'status-error');
        statusDiv.style.display = 'block';
    }

    function hideStatus() {
        statusDiv.style.display = 'none';
        statusDiv.className = 'status-message';
    }

    function resetButton() {
        submitBtn.disabled = false;
        submitBtn.innerHTML = '<span>Send message</span>';
    }

    function setLoading() {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span>Sending…</span> ' + spinner.outerHTML;
    }

    form.addEventListener('submit', async function(e) {
        e.preventDefault();

        // 1. Honeypot check (if filled, it's a bot)
        const honeypot = document.getElementById('website_url').value;
        if (honeypot.trim() !== '') {
            showStatus('✅ Message sent (bot ignored).', true);
            form.reset();
            generateCaptcha();
            return;
        }

        // 2. Validate CAPTCHA input is a number
        const captchaInput = document.getElementById('captchaAnswer').value.trim();
        if (captchaInput === '' || isNaN(captchaInput)) {
            showStatus('❌ Please enter a valid number for the CAPTCHA.', false);
            return;
        }

        // 3. Basic client-side validation
        const name = document.getElementById('name').value.trim();
        const email = document.getElementById('email').value.trim();
        const message = document.getElementById('message').value.trim();

        if (name.length < 2) {
            showStatus('❌ Please enter your full name.', false);
            return;
        }
        if (!email.includes('@') || !email.includes('.')) {
            showStatus('❌ Please enter a valid email address.', false);
            return;
        }
        if (message.length < 5) {
            showStatus('❌ Message should be at least 5 characters.', false);
            return;
        }

        // 4. Prepare FormData
        const formData = new FormData(form);
        if (currentCaptchaToken) {
            formData.append('captcha_token', currentCaptchaToken);
        }

        // 5. Show loading
        hideStatus();
        setLoading();

        try {
            const response = await fetch('send-email.php', {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });

            if (!response.ok) {
                throw new Error(`Server responded with ${response.status}`);
            }

            const result = await response.json();

            if (result.success) {
                showStatus('✅ ' + (result.message || 'Message sent successfully!'), true);
                form.reset();
                generateCaptcha();
            } else {
                showStatus('❌ ' + (result.message || 'Something went wrong. Please try again.'), false);
                if (result.captcha_invalid) {
                    generateCaptcha();
                }
            }
        } catch (error) {
            console.error('AJAX error:', error);
            showStatus('⚠️ Network error. Please check your connection and try again.', false);
        } finally {
            resetButton();
        }
    });

    // Hide status when user starts typing again
    ['name', 'email', 'message', 'captchaAnswer'].forEach(id => {
        document.getElementById(id).addEventListener('input', function() {
            if (statusDiv.style.display === 'block') {
                setTimeout(hideStatus, 100);
            }
        });
    });

    form.addEventListener('reset', function() {
        generateCaptcha();
        hideStatus();
        resetButton();
    });

    document.getElementById('refreshCaptcha').addEventListener('click', hideStatus);
})();