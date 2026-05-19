/* ================= HELPERS ================= */
const $ = id => document.getElementById(id);

const storage = {
    get: key => JSON.parse(localStorage.getItem(key)),
    set: (key, value) => localStorage.setItem(key, JSON.stringify(value))
};

/* ================= PAGE SWITCH ================= */
function showPage(id) {
    document.querySelectorAll(".page").forEach(p => p.classList.remove("active"));
    $(id).classList.add("active");
}

/* ================= PROFILE ================= */
function saveProfile() {
    const profile = {
        name: nameInput.value.trim(),
        location: locationInput.value.toLowerCase().trim(),
        skill: skillInput.value,
        wage: Number(wageInput.value)
    };

    storage.set("profile", profile);
    updateProfileUI(profile);
    toast("Profile updated successfully");
}

function updateProfileUI(p) {
    profileName.textContent = p.name || "Worker";
    profileSkill.textContent = p.skill || "Skill";
    profileLocation.textContent = p.location || "Location";
}

/* ================= PROFILE IMAGE ================= */
/* ================= TAB SWITCH ================= */
function openTab(tabId) {
    document.querySelectorAll(".tab").forEach(t => t.classList.remove("active"));
    document.querySelectorAll(".tab-content").forEach(c => c.classList.remove("active"));

    document.querySelector(`[onclick="openTab('${tabId}')"]`).classList.add("active");
    document.getElementById(tabId).classList.add("active");
}

/* ================= SAVE PROFILE ================= */
function saveProfile() {
    const profile = {
        name: nameInput.value.trim(),
        phone: phoneInput.value.trim(),
        location: locationInput.value.trim(),
        skill: skillInput.value,
        wage: wageInput.value
    };

    localStorage.setItem("labourProfile", JSON.stringify(profile));
    updateProfileUI(profile);
    showToast("Profile updated successfully");
}

/* ================= UPDATE UI ================= */
function updateProfileUI(p) {
    profileName.textContent = p.name || "Worker Name";
    profileSkill.textContent = p.skill || "Skill";
    profileLocation.textContent = p.location || "Location";
}

/* ================= PROFILE IMAGE ================= */
picUpload.addEventListener("change", () => {
    const file = picUpload.files[0];
    if (!file || !file.type.startsWith("image")) return;

    const reader = new FileReader();
    reader.onload = () => {
        profilePic.src = reader.result;
        localStorage.setItem("profileImage", reader.result);
    };
    reader.readAsDataURL(file);
});

/* ================= LOAD DATA ================= */
document.addEventListener("DOMContentLoaded", () => {
    const profile = JSON.parse(localStorage.getItem("labourProfile"));
    if (profile) {
        nameInput.value = profile.name;
        phoneInput.value = profile.phone;
        locationInput.value = profile.location;
        skillInput.value = profile.skill;
        wageInput.value = profile.wage;
        updateProfileUI(profile);
    }

    const img = localStorage.getItem("profileImage");
    if (img) profilePic.src = img;
});

/* ================= TOAST ================= */
function showToast(msg) {
    const toast = document.createElement("div");
    toast.textContent = msg;
    toast.style.cssText = `
        position: fixed;
        bottom: 24px;
        right: 24px;
        background: #2563eb;
        color: white;
        padding: 14px 20px;
        border-radius: 14px;
        box-shadow: 0 12px 30px rgba(0,0,0,0.2);
        z-index: 999;
    `;
    document.body.appendChild(toast);
    setTimeout(() => toast.remove(), 2500);
}

/* ================= JOB DATA ================= */
/* =====================================================
   JOB DATA
===================================================== */
const jobs = [
    { id: 1, title: "Electrician Work", job: "electrician", location: "chennai", wage: 900, posted: "2026-01-10" },
    { id: 2, title: "Plumbing Job", job: "plumber", location: "bangalore", wage: 700, posted: "2026-01-12" },
    { id: 3, title: "House Wiring", job: "electrician", location: "chennai", wage: 1100, posted: "2026-01-15" },
    { id: 4, title: "Mason Work", job: "mason", location: "coimbatore", wage: 850, posted: "2026-01-18" }
];

/* =====================================================
   JOB STATUS
   available | applied | accepted | rejected
===================================================== */
let jobStatus = JSON.parse(localStorage.getItem("jobStatus")) || {};

/* =====================================================
   FILTER JOBS
===================================================== */
function filterJobs() {
    const location = document.getElementById("filterLocation").value.toLowerCase().trim();
    const jobType = document.getElementById("filterJob").value;
    const minWage = Number(document.getElementById("filterWage").value) || 0;
    const selectedDate = document.getElementById("filterDate").value;

    const jobList = document.getElementById("jobList");
    jobList.innerHTML = "";

    const filteredJobs = jobs.filter(job =>
        (!location || job.location.includes(location)) &&
        (!jobType || job.job === jobType) &&
        job.wage >= minWage &&
        (!selectedDate || job.posted === selectedDate)
    );

    if (!filteredJobs.length) {
        jobList.innerHTML = `<div class="no-jobs">No jobs available</div>`;
        return;
    }

    filteredJobs.forEach(renderJob);
}

/* =====================================================
   RENDER JOB CARD
===================================================== */
function renderJob(job) {
    const jobList = document.getElementById("jobList");
    const status = jobStatus[job.id] || "available";

    let statusHTML = "";
    let actionHTML = "";

    /* STATUS BADGE */
    if (status !== "available") {
        statusHTML = `<div class="job-status ${status}">${capitalize(status)}</div>`;
    }

    /* BUTTON LOGIC */
    if (status === "available") {
        actionHTML = `<button class="apply-btn" onclick="applyJob(${job.id})">Apply</button>`;
    } 
    else if (status === "applied") {
        actionHTML = `<button class="cancel-btn" onclick="cancelJob(${job.id})">Cancel</button>`;
    }
    // accepted / rejected → NO BUTTONS

    const card = document.createElement("div");
    card.className = "job-card";

    card.innerHTML = `
        ${statusHTML}
        <h3>${job.title}</h3>
        <p><strong>Job:</strong> ${capitalize(job.job)}</p>
        <p><strong>Location:</strong> ${capitalize(job.location)}</p>
        <p><strong>Wage:</strong> ₹${job.wage} / day</p>
        <p><strong>Posted:</strong> ${formatDate(job.posted)}</p>
        ${actionHTML}
    `;

    jobList.appendChild(card);
}

/* =====================================================
   APPLY JOB
===================================================== */
function applyJob(jobId) {
    jobStatus[jobId] = "applied";
    saveStatus();
    filterJobs();
}

/* =====================================================
   CANCEL JOB (ONLY BEFORE DECISION)
===================================================== */
function cancelJob(jobId) {
    delete jobStatus[jobId]; // back to available
    saveStatus();
    filterJobs();
}

/* =====================================================
   EMPLOYER DECISION (FROM BACKEND / ADMIN)
===================================================== */
function employerDecision(jobId, decision) {
    if (decision !== "accepted" && decision !== "rejected") return;

    jobStatus[jobId] = decision;
    saveStatus();
    filterJobs();
}

/* =====================================================
   STORAGE
===================================================== */
function saveStatus() {
    localStorage.setItem("jobStatus", JSON.stringify(jobStatus));
}

/* =====================================================
   HELPERS
===================================================== */
function capitalize(text) {
    return text.charAt(0).toUpperCase() + text.slice(1);
}

function formatDate(date) {
    return new Date(date).toLocaleDateString("en-IN", {
        day: "2-digit",
        month: "short",
        year: "numeric"
    });
}

/* =====================================================
   INITIAL LOAD
===================================================== */
document.addEventListener("DOMContentLoaded", filterJobs);


/* ================= AVAILABILITY ================= */
/* ================= AVAILABILITY CALENDAR ================= */

let currentDate = new Date();
let availability =
    JSON.parse(localStorage.getItem("availability")) || {};

/* Day labels */
const days = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];

/* Render Calendar */
function renderCalendar() {
    const calendar = document.getElementById("calendar");
    const monthYear = document.getElementById("monthYear");

    calendar.innerHTML = "";

    const year = currentDate.getFullYear();
    const month = currentDate.getMonth();

    monthYear.textContent = currentDate.toLocaleDateString("en-IN", {
        month: "long",
        year: "numeric"
    });

    /* Day headers */
    days.forEach(day => {
        const label = document.createElement("div");
        label.textContent = day;
        label.className = "day-label";
        calendar.appendChild(label);
    });

    const firstDay = new Date(year, month, 1).getDay();
    const totalDays = new Date(year, month + 1, 0).getDate();

    /* Empty cells */
    for (let i = 0; i < firstDay; i++) {
        calendar.appendChild(document.createElement("div"));
    }

    /* Dates */
    for (let day = 1; day <= totalDays; day++) {
        const dateKey = `${year}-${month + 1}-${day}`;
        const cell = document.createElement("div");
        cell.textContent = day;
        cell.className = "calendar-date";

        if (availability[dateKey] === "available") {
            cell.classList.add("available");
        }

        if (availability[dateKey] === "unavailable") {
            cell.classList.add("unavailable");
        }

        /* Today highlight */
        const today = new Date();
        if (
            day === today.getDate() &&
            month === today.getMonth() &&
            year === today.getFullYear()
        ) {
            cell.classList.add("today");
        }

        cell.onclick = () => toggleAvailability(dateKey, cell);
        calendar.appendChild(cell);
    }
}

/* Toggle availability — saves to localStorage AND to DB (for employer calendar filter) */
function toggleAvailability(dateKey, cell) {
    if (!availability[dateKey]) {
        availability[dateKey] = "a";            /* 'a' = available */
        cell.className = "calendar-date available";
    } else if (availability[dateKey] === "a") {
        availability[dateKey] = "u";            /* 'u' = unavailable */
        cell.className = "calendar-date unavailable";
    } else {
        delete availability[dateKey];
        cell.className = "calendar-date";
    }
    localStorage.setItem("lc_availability", JSON.stringify(availability));
    /* Persist to DB so employer calendar filter works */
    const today2 = new Date();
    const todayKey = `${today2.getFullYear()}-${today2.getMonth()+1}-${today2.getDate()}`;
    const allVals = Object.values(availability);
    const nAvail   = allVals.filter(v => v === "a").length;
    const nUnavail = allVals.filter(v => v === "u").length;
    let overallStatus = "available";
    if (availability[todayKey] === "u") overallStatus = "unavailable";
    else if (nUnavail > nAvail)         overallStatus = "busy";
    const fd = new FormData();
    fd.append("availability_data", JSON.stringify(availability));
    fd.append("availability",      overallStatus);
    fetch("save_availability.php", { method: "POST", body: fd }).catch(() => {});
}

/* Change month */
function changeMonth(direction) {
    currentDate.setMonth(currentDate.getMonth() + direction);
    renderCalendar();
}

/* Load */
document.addEventListener("DOMContentLoaded", renderCalendar);



/*******************/

/* ======================================================
   WORK REQUEST STORAGE
   status: pending | accepted | rejected
====================================================== */

let workRequests =
    JSON.parse(localStorage.getItem("labourWorkRequests")) || [];

/* ======================================================
   LOAD WORK REQUESTS
====================================================== */
function loadWorkRequests() {
    const container = document.getElementById("workRequestList");
    container.innerHTML = "";

    if (workRequests.length === 0) {
        container.innerHTML = `
            <div class="empty-state">
                No work requests received
            </div>`;
        return;
    }

    workRequests.forEach(req => {
        const card = document.createElement("div");
        card.className = "work-card";

        let actionButtons = "";
        if (req.status === "pending") {
            actionButtons = `
                <div class="card-actions">
                    <button class="accept-btn" onclick="updateRequest(${req.id}, 'accepted')">
                        Accept
                    </button>
                    <button class="reject-btn" onclick="updateRequest(${req.id}, 'rejected')">
                        Reject
                    </button>
                </div>
            `;
        }

        card.innerHTML = `
            <span class="status-badge status-${req.status}">
                ${req.status}
            </span>

            <h3>${req.jobTitle}</h3>
            <p><strong>Employer:</strong> ${req.employer}</p>
            <p><strong>Work Date:</strong> ${formatDate(req.date)}</p>
            <p><strong>Location:</strong> ${req.location}</p>
            <p><strong>Wage:</strong> ₹${req.wage} / day</p>

            ${actionButtons}
        `;

        container.appendChild(card);
    });
}

/* ======================================================
   ACCEPT / REJECT
====================================================== */
function updateRequest(id, status) {
    workRequests = workRequests.map(req =>
        req.id === id ? { ...req, status } : req
    );

    saveRequests();
    loadWorkRequests();
}

/* ======================================================
   STORAGE
====================================================== */
function saveRequests() {
    localStorage.setItem("labourWorkRequests", JSON.stringify(workRequests));
}

/* ======================================================
   DEMO DATA (REMOVE WHEN CONNECT BACKEND)
====================================================== */
function demoAddRequest() {
    workRequests.push({
        id: Date.now(),
        jobTitle: "Plumbing Repair Work",
        employer: "RK Constructions",
        date: "2026-01-22",
        location: "Chennai",
        wage: 1200,
        status: "pending"
    });

    saveRequests();
    loadWorkRequests();
}

/* ======================================================
   HELPERS
====================================================== */
function formatDate(date) {
    return new Date(date).toLocaleDateString("en-IN", {
        day: "2-digit",
        month: "short",
        year: "numeric"
    });
}



/* ================= EARNINGS ================= */


/* ===============================
   LOAD EARNINGS
   Only ACCEPTED work requests
================================ */
/* ===============================
   LOAD EARNINGS (PRO)
================================ */
function loadEarnings() {

    const earningsList = document.getElementById("earningsList");
    const totalEarningsEl = document.getElementById("totalEarnings");
    const totalJobsEl = document.getElementById("totalJobs");
    const averageWageEl = document.getElementById("averageWage");

    earningsList.innerHTML = "";

    let workRequests =
        JSON.parse(localStorage.getItem("labourWorkRequests")) || [];

    // Only accepted jobs count
    let acceptedJobs = workRequests.filter(
        job => job.status === "accepted"
    );

    if (acceptedJobs.length === 0) {
        earningsList.innerHTML = `
            <div class="no-earnings">
                No earnings available yet
            </div>`;
        totalEarningsEl.textContent = "₹0";
        totalJobsEl.textContent = "0";
        averageWageEl.textContent = "₹0";
        return;
    }

    let totalAmount = 0;

    acceptedJobs.forEach(job => {
        totalAmount += job.wage;

        const card = document.createElement("div");
        card.className = "earning-row";

        card.innerHTML = `
            <h4>${job.jobTitle}</h4>

            <div class="earning-meta">
                <span><b>Date:</b> ${formatDate(job.date)}</span>
                <span><b>Location:</b> ${job.location}</span>
                <span><b>Employer:</b> ${job.employer}</span>
            </div>

            <div class="earning-amount">
                ₹${job.wage}
            </div>
        `;

        earningsList.appendChild(card);
    });

    totalEarningsEl.textContent = `₹${totalAmount}`;
    totalJobsEl.textContent = acceptedJobs.length;
    averageWageEl.textContent =
        `₹${Math.round(totalAmount / acceptedJobs.length)}`;
}