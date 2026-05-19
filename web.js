/* ============================================================
   LabourConnect – web.js (Landing Page)
   ============================================================ */

// ---- Navbar scroll effect ----
const navbar = document.getElementById('navbar');
window.addEventListener('scroll', () => {
  navbar.classList.toggle('scrolled', window.scrollY > 40);
});

// ---- Hamburger / Mobile Menu ----
const hamburger = document.getElementById('hamburger');
const mobileMenu = document.getElementById('mobileMenu');

hamburger.addEventListener('click', () => {
  const open = mobileMenu.classList.toggle('open');
  hamburger.classList.toggle('open', open);
  hamburger.setAttribute('aria-expanded', open);
});

function closeMobileMenu() {
  mobileMenu.classList.remove('open');
  hamburger.classList.remove('open');
  hamburger.setAttribute('aria-expanded', false);
}

// Close mobile menu on outside click
document.addEventListener('click', (e) => {
  if (!hamburger.contains(e.target) && !mobileMenu.contains(e.target)) {
    closeMobileMenu();
  }
});

// ---- Smooth scroll for nav links ----
document.querySelectorAll('a[href^="#"]').forEach(link => {
  link.addEventListener('click', (e) => {
    const target = document.querySelector(link.getAttribute('href'));
    if (target) {
      e.preventDefault();
      target.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  });
});

// ---- Contact Form (client-side validation + AJAX) ----
const contactForm = document.getElementById('contactForm');
const contactMsg  = document.getElementById('contactMsg');

if (contactForm) {
  contactForm.addEventListener('submit', (e) => {
    e.preventDefault();
    contactMsg.className = 'form-feedback';
    contactMsg.textContent = '';

    const name    = document.getElementById('cName').value.trim();
    const email   = document.getElementById('cEmail').value.trim();
    const message = document.getElementById('cMessage').value.trim();
    const emailRx = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

    if (!name || name.length < 2) {
      showMsg('Please enter your full name (at least 2 characters).', 'error'); return;
    }
    if (!emailRx.test(email)) {
      showMsg('Please enter a valid email address.', 'error'); return;
    }
    if (!message || message.length < 10) {
      showMsg('Please enter a message (at least 10 characters).', 'error'); return;
    }

    const submitBtn = contactForm.querySelector('button[type="submit"]');
    submitBtn.disabled = true;
    submitBtn.textContent = 'Sending…';

    const fd = new FormData(contactForm);
    fetch('contact.php', { method: 'POST', body: fd })
      .then(r => r.json())
      .then(data => {
        if (data.success) {
          showMsg('✓ Message sent successfully! We\'ll get back to you soon.', 'success');
          contactForm.reset();
        } else {
          showMsg(data.message || 'Something went wrong. Please try again.', 'error');
        }
      })
      .catch(() => showMsg('Network error. Please check your connection.', 'error'))
      .finally(() => {
        submitBtn.disabled = false;
        submitBtn.innerHTML = 'Send Message <i class="fas fa-paper-plane"></i>';
      });
  });
}

function showMsg(text, type) {
  contactMsg.className = 'form-feedback ' + type;
  contactMsg.textContent = text;
}