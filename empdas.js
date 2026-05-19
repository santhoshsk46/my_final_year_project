/* ============================================================
   LabourConnect – empdas.js (Employer Dashboard) — FIXED
   ============================================================ */

let jobs = [];
let completedJobs = 0;

const labourers = [
    { id:1, name:"Ravi",  skill:"Mason",      location:"Chennai",   wage:800, experience:5, about:"Expert Mason",          rating:4.2, ratingsCount:5, available:true },
    { id:2, name:"Kumar", skill:"Electrician",location:"Bangalore", wage:900, experience:7, about:"Certified Electrician",  rating:4.6, ratingsCount:8, available:true }
];

/* ---- SECTION SWITCH ---- */
function showSection(id) {
    document.querySelectorAll('.section').forEach(s => s.classList.remove('active'));
    document.getElementById(id).classList.add('active');
}

/* ---- DASHBOARD ---- */
function updateDashboard() {
    document.querySelector("#jobCount strong").innerText    = jobs.length;
    document.querySelector("#completedCount strong").innerText = completedJobs;
}

/* ---- POST JOB ---- */
document.getElementById("workForm").addEventListener("submit", e => {
    e.preventDefault();
    jobs.push({
        id:      Date.now(),
        title:   document.getElementById("jobTitle").value,
        desc:    document.getElementById("jobDesc").value,
        budget:  document.getElementById("jobBudget").value,
        date:    document.getElementById("jobDate").value,
        skill:   document.getElementById("jobSkill").value,
        status:  "Open",
        labourer: null
    });
    renderJobs();
    updateDashboard();
    e.target.reset();
});

/* ---- JOB LIST ---- */
function renderJobs() {
    const jobList = document.getElementById("jobList");
    jobList.innerHTML = "";
    jobs.forEach(j => {
        jobList.innerHTML += `
        <div class="job-card">
            <h3>${j.title}</h3>
            <p>${j.desc}</p>
            <p>₹${j.budget} • ${j.skill}</p>
            <div class="status">Status: ${j.status}</div>
            ${j.status === "In Progress"
                ? `<button onclick="completeJob(${j.id})">Mark Completed</button>`
                : ""}
        </div>`;
    });
}

/* ---- LABOURERS (single renderLabourers — FIX: was defined twice) ---- */
function renderLabourers(list) {
    const labourList = document.getElementById("labourList");
    labourList.innerHTML = "";
    list.forEach(l => {
        labourList.innerHTML += `
        <div class="labour-card">
            <h3>${l.name}</h3>
            <p>${l.skill} • ${l.location}</p>
            <p>⭐ ${l.rating.toFixed(1)} (${l.ratingsCount})</p>
            <button onclick="viewProfile(${l.id})">View Profile</button>
        </div>`;
    });
}

/* ---- SEARCH (single listener set — FIX: was registered twice) ---- */
function applySearch() {
    const skill     = document.getElementById("skillFilter").value.toLowerCase();
    const location  = document.getElementById("locationFilter").value.toLowerCase();
    const wage      = Number(document.getElementById("wageFilter").value) || Infinity;

    renderLabourers(labourers.filter(l =>
        (!skill    || l.skill.toLowerCase().includes(skill)) &&
        (!location || l.location.toLowerCase().includes(location)) &&
        l.wage <= (wage === 0 ? Infinity : wage)
    ));
}

["skillFilter", "locationFilter", "wageFilter"].forEach(id => {
    document.getElementById(id).addEventListener("input", applySearch);
});

function clearFilters() {
    document.getElementById("skillFilter").value    = "";
    document.getElementById("locationFilter").value = "";
    document.getElementById("wageFilter").value     = "";
    renderLabourers(labourers);
}

/* ---- PROFILE MODAL ---- */
function viewProfile(id) {
    const l = labourers.find(x => x.id === id);
    document.getElementById("modalData").innerHTML = `
        <h2>${l.name}</h2>
        <p>${l.skill} • ${l.location}</p>
        <p>Experience: ${l.experience} yrs</p>
        <p>${l.about}</p>
        <p>Wage: ₹${l.wage}/day</p>
        <p>⭐ ${l.rating.toFixed(1)}</p>
        <button onclick="assignJob(${l.id})">Assign Job</button>`;
    document.getElementById("profileModal").style.display = "block";
}

function assignJob(labourId) {
    const openJob = jobs.find(j => j.status === "Open");
    if (!openJob) { alert("No open job available to assign."); return; }
    openJob.status   = "In Progress";
    openJob.labourer = labourId;
    renderJobs();
    closeModal();
}

/* ---- COMPLETE & RATE ---- */
function completeJob(id) {
    const job = jobs.find(j => j.id === id);
    job.status = "Completed";
    completedJobs++;
    rateLabourer(job.labourer);
    renderJobs();
    updateDashboard();
}

function rateLabourer(labourId) {
    const l = labourers.find(x => x.id === labourId);
    document.getElementById("modalData").innerHTML = `
        <h2>Rate ${l.name}</h2>
        <div class="rating">
            ${[1,2,3,4,5].map(i =>
                `<span onclick="submitRating(${labourId},${i})">★</span>`
            ).join("")}
        </div>`;
    document.getElementById("profileModal").style.display = "block";
}

function submitRating(id, val) {
    const l = labourers.find(x => x.id === id);
    l.rating = (l.rating * l.ratingsCount + val) / (++l.ratingsCount);
    closeModal();
    renderLabourers(labourers);
}

function closeModal() {
    document.getElementById("profileModal").style.display = "none";
}

/* ---- INIT ---- */
renderLabourers(labourers);
updateDashboard();