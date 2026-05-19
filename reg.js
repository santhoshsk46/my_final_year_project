/* ============================================================
   LabourConnect – reg.js (Registration Page)
   ============================================================ */

let selectedRole = 'labour';

// ---- Role Selection ----
function selectRole(role) {
  selectedRole = role;

  const roleInput = document.getElementById('role');
  if (roleInput) roleInput.value = role;

  document.querySelectorAll('.role-btn').forEach(btn => btn.classList.remove('active'));
  document.getElementById('tab-' + role)?.classList.add('active');

  // Show/hide role-specific fields
  const skillsGroup  = document.getElementById('skillsGroup');
  const idProofGroup = document.getElementById('idProofGroup');
  const companyGroup = document.getElementById('companyGroup');

  if (role === 'labour') {
    skillsGroup?.classList.remove('hidden');
    idProofGroup?.classList.remove('hidden');
    companyGroup?.classList.add('hidden');
    document.getElementById('company').value = '';
  } else {
    skillsGroup?.classList.add('hidden');
    idProofGroup?.classList.add('hidden');
    companyGroup?.classList.remove('hidden');
    document.getElementById('skills').value = '';
  }

  clearAllErrors();
  clearMessages();
}

// ---- Password Toggle ----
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

// ---- File Upload ----
const fileInput   = document.getElementById('idProof');
const fileDrop    = document.getElementById('fileDrop');
const fileDropInner = document.getElementById('fileDropInner');
const filePreview = document.getElementById('filePreview');
const fileNameEl  = document.getElementById('fileName');
const removeFile  = document.getElementById('removeFile');

function setFileDisplay(file) {
  if (file) {
    fileDropInner.classList.add('hidden');
    filePreview.classList.remove('hidden');
    fileDrop.classList.add('has-file');
    fileNameEl.textContent = file.name + ' (' + (file.size / 1024).toFixed(1) + ' KB)';
  } else {
    fileDropInner.classList.remove('hidden');
    filePreview.classList.add('hidden');
    fileDrop.classList.remove('has-file');
    fileNameEl.textContent = '';
  }
}

if (fileInput) {
  fileInput.addEventListener('change', () => {
    setFileDisplay(fileInput.files[0] || null);
  });
}

if (removeFile) {
  removeFile.addEventListener('click', (e) => {
    e.stopPropagation();
    fileInput.value = '';
    setFileDisplay(null);
  });
}

// Drag-and-drop visual feedback
if (fileDrop) {
  fileDrop.addEventListener('dragover', (e) => { e.preventDefault(); fileDrop.classList.add('drag-over'); });
  fileDrop.addEventListener('dragleave', () => fileDrop.classList.remove('drag-over'));
  fileDrop.addEventListener('drop', (e) => {
    e.preventDefault();
    fileDrop.classList.remove('drag-over');
    if (e.dataTransfer.files[0]) {
      const dt = new DataTransfer();
      dt.items.add(e.dataTransfer.files[0]);
      fileInput.files = dt.files;
      setFileDisplay(fileInput.files[0]);
    }
  });
}

// ---- Real-time Validation ----
const fields = {
  name:     { el: document.getElementById('name'),     err: document.getElementById('nameError') },
  phone:    { el: document.getElementById('phone'),    err: document.getElementById('phoneError') },
  location: { el: document.getElementById('location'), err: document.getElementById('locationError') },
  password: { el: document.getElementById('password'), err: document.getElementById('passwordError') },
};

fields.name.el?.addEventListener('input', () => {
  const v = fields.name.el.value.trim();
  if (v.length > 0 && v.length < 2) setFieldError(fields.name, 'Name must be at least 2 characters.');
  else clearFieldError(fields.name);
});

fields.phone.el?.addEventListener('input', () => {
  fields.phone.el.value = fields.phone.el.value.replace(/\D/g, '').slice(0, 10);
  const v = fields.phone.el.value;
  if (v.length > 0 && !/^\d{10}$/.test(v)) setFieldError(fields.phone, 'Must be exactly 10 digits.');
  else clearFieldError(fields.phone);
});

fields.password.el?.addEventListener('input', () => {
  const v = fields.password.el.value;
  if (v.length > 0 && v.length < 6) setFieldError(fields.password, 'Minimum 6 characters required.');
  else clearFieldError(fields.password);
});

// ---- Form Submit ----
const registerForm = document.getElementById('registerForm');
const message      = document.getElementById('message');
const registerBtn  = document.getElementById('registerButton');
const btnText      = document.getElementById('btnText');
const btnIcon      = document.getElementById('btnIcon');
const spinner      = document.getElementById('spinner');

if (registerForm) {
  registerForm.addEventListener('submit', function (e) {
    e.preventDefault();
    clearAllErrors();
    clearMessages();

    const name     = fields.name.el.value.trim();
    const phone    = fields.phone.el.value.trim();
    const location = fields.location.el.value.trim();
    const password = fields.password.el.value;
    const skills   = document.getElementById('skills')?.value;
    const idProofFiles = document.getElementById('idProof')?.files;
    const company  = document.getElementById('company')?.value.trim();
    let valid = true;

    // Common fields
    if (!name || name.length < 2) {
      setFieldError(fields.name, 'Please enter your full name (at least 2 characters).'); valid = false;
    }
    if (!/^\d{10}$/.test(phone)) {
      setFieldError(fields.phone, 'Please enter a valid 10-digit mobile number.'); valid = false;
    }
    if (!location || location.length < 2) {
      setFieldError(fields.location, 'Please enter your location.'); valid = false;
    }
    if (password.length < 6) {
      setFieldError(fields.password, 'Password must be at least 6 characters.'); valid = false;
    }

    // Role-specific
    if (selectedRole === 'labour') {
      if (!skills) {
        showError('skillsError', 'Please select your primary skill.');
        document.getElementById('skills')?.classList.add('error');
        valid = false;
      }
      if (!idProofFiles || idProofFiles.length === 0) {
        showError('idProofError', 'Please upload your Aadhaar / ID proof.'); valid = false;
      } else {
        const file = idProofFiles[0];
        const ext  = file.name.split('.').pop().toLowerCase();
        if (!['jpg','jpeg','png','pdf'].includes(ext)) {
          showError('idProofError', 'Only JPG, PNG, or PDF files are allowed.'); valid = false;
        } else if (file.size > 2 * 1024 * 1024) {
          showError('idProofError', 'File size must not exceed 2 MB.'); valid = false;
        }
      }
    } else if (selectedRole === 'employer') {
      if (!company || company.length < 2) {
        showError('companyError', 'Please enter your company or business name.');
        document.getElementById('company')?.classList.add('error');
        valid = false;
      }
    }

    if (!valid) return;

    setLoading(true);

    const fd = new FormData(registerForm);
    fetch('reg.php', { method: 'POST', body: fd })
      .then(r => r.json())
      .then(data => {
        if (data.success) {
          showMsg('✓ Account created! Redirecting to your dashboard…', 'success');
          setTimeout(() => { window.location.href = data.redirect || 'home.html'; }, 1800);
        } else {
          showMsg(data.message || 'Registration failed. Please try again.', 'error');
          setLoading(false);
        }
      })
      .catch(() => {
        showMsg('Network error. Please check your connection.', 'error');
        setLoading(false);
      });
  });
}

// ---- Helpers ----
function setLoading(loading) {
  registerBtn.disabled = loading;
  btnText.textContent = loading ? 'Creating account…' : 'Create Account';
  btnIcon.style.display = loading ? 'none' : 'inline-block';
  spinner.classList.toggle('hidden', !loading);
}

function showMsg(text, type) {
  message.textContent = text;
  message.className = 'form-feedback ' + type;
}

function clearMessages() {
  message.textContent = '';
  message.className = 'form-feedback';
}

function setFieldError(field, msg) {
  field.el.classList.add('error');
  field.err.textContent = msg;
}

function clearFieldError(field) {
  field.el.classList.remove('error');
  field.err.textContent = '';
}

function showError(id, msg) {
  const el = document.getElementById(id);
  if (el) el.textContent = msg;
}

function clearAllErrors() {
  Object.values(fields).forEach(f => clearFieldError(f));
  ['nameError','phoneError','locationError','passwordError',
   'skillsError','idProofError','companyError'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.textContent = '';
  });
  document.querySelectorAll('.input-wrap input, .input-wrap select')
    .forEach(el => el.classList.remove('error'));
}

// ---- Init ----
selectRole('labour');