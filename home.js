/* ============================================================
   LabourConnect – home.js (Login Page)  (FIXED)
   FIX: fallback redirect was 'dashboard.php' (doesn't exist)
        Now uses data.redirect from server response only
   ============================================================ */

let selectedRole = 'labour';

function selectRole(role) {
  selectedRole = role;
  const roleInput = document.getElementById('role');
  if (roleInput) roleInput.value = role;
  document.querySelectorAll('.role-btn').forEach(btn => btn.classList.remove('active'));
  const tabMap = { labour: 'tab-labour', employer: 'tab-employer', admin: 'tab-admin' };
  const activeTab = document.getElementById(tabMap[role]);
  if (activeTab) activeTab.classList.add('active');
  clearMessages();
}

const togglePass    = document.getElementById('togglePass');
const passwordInput = document.getElementById('password');
const toggleIcon    = document.getElementById('togglePassIcon');
if (togglePass) {
  togglePass.addEventListener('click', () => {
    const visible = passwordInput.type === 'text';
    passwordInput.type = visible ? 'password' : 'text';
    toggleIcon.className = visible ? 'fas fa-eye' : 'fas fa-eye-slash';
  });
}

const mobileInput   = document.getElementById('mobile');
const mobileError   = document.getElementById('mobileError');
const passwordError = document.getElementById('passwordError');

if (mobileInput) {
  mobileInput.addEventListener('input', () => {
    mobileInput.value = mobileInput.value.replace(/\D/g, '').slice(0, 10);
    if (mobileInput.value.length > 0 && !/^\d{10}$/.test(mobileInput.value))
      setFieldError(mobileInput, mobileError, 'Must be exactly 10 digits.');
    else clearFieldError(mobileInput, mobileError);
  });
}
if (passwordInput) {
  passwordInput.addEventListener('input', () => {
    if (passwordInput.value.length > 0 && passwordInput.value.length < 6)
      setFieldError(passwordInput, passwordError, 'Minimum 6 characters required.');
    else clearFieldError(passwordInput, passwordError);
  });
}

const loginForm = document.getElementById('loginForm');
const message   = document.getElementById('message');
const loginBtn  = document.getElementById('loginButton');
const btnText   = document.getElementById('btnText');
const btnIcon   = document.getElementById('btnIcon');
const spinner   = document.getElementById('spinner');

if (loginForm) {
  loginForm.addEventListener('submit', function (e) {
    e.preventDefault();
    clearMessages();
    const mobile   = mobileInput.value.trim();
    const password = passwordInput.value;
    let valid = true;
    if (!/^\d{10}$/.test(mobile)) {
      setFieldError(mobileInput, mobileError, 'Please enter a valid 10-digit mobile number.');
      valid = false;
    }
    if (password.length < 6) {
      setFieldError(passwordInput, passwordError, 'Password must be at least 6 characters.');
      valid = false;
    }
    if (!valid) return;
    setLoading(true);

    fetch('login.php', { method: 'POST', body: new FormData(loginForm) })
      .then(r => r.json())
      .then(data => {
        if (data.success) {
          showMsg('✓ Login successful! Redirecting…', 'success');
          // FIX: removed broken fallback 'dashboard.php' — use only server-provided redirect
          setTimeout(() => { window.location.href = data.redirect; }, 1000);
        } else {
          showMsg(data.message || 'Invalid credentials.', 'error');
          setLoading(false);
        }
      })
      .catch(() => { showMsg('Network error. Please check your connection.', 'error'); setLoading(false); });
  });
}

function setLoading(loading) {
  loginBtn.disabled = loading;
  btnText.textContent = loading ? 'Signing in…' : 'Login';
  btnIcon.style.display = loading ? 'none' : 'inline-block';
  spinner.classList.toggle('hidden', !loading);
}
function showMsg(text, type)  { message.textContent = text; message.className = 'form-feedback ' + type; }
function clearMessages()      { message.textContent = ''; message.className = 'form-feedback'; }
function setFieldError(input, el, msg) { input.classList.add('error'); el.textContent = msg; }
function clearFieldError(input, el)    { input.classList.remove('error'); el.textContent = ''; }

selectRole('labour');