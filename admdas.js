/* ============================================================
   LabourConnect – admdas.js (Admin Dashboard) — FIXED
   ============================================================ */

/* ---- DATA ---- */
const labourers = [
    { id: "LAB101", name: "Ravi Kumar", skill: "Electrician", status: "Active" },
    { id: "LAB102", name: "Manoj",      skill: "Plumber",     status: "Suspended" }
];

const employees = [
    { id: "EMP201", name: "Arun",    company: "SkyBuild Pvt Ltd", status: "Active" },
    { id: "EMP202", name: "Karthik", company: "UrbanWorks",       status: "Blocked" }
];

const jobs = [
    { job: "House Wiring", employer: "Arun", status: "Pending" }
];

const reports = [
    { by: "Labourer", against: "Employee - Arun",  category: "Payment Issue", priority: "High",   status: "Open" },
    { by: "Employee", against: "Labourer - Ravi",  category: "Fake Profile",  priority: "Medium", status: "Open" }
];

/* ---- NAVIGATION ---- */
function openSection(id) {
    document.querySelectorAll('.section').forEach(s => s.classList.remove('show'));
    document.getElementById(id).classList.add('show');
    document.querySelectorAll('.sidebar nav a').forEach(a => a.classList.remove('active'));
    event.target.classList.add('active');
}

/* ---- DASHBOARD ---- */
function updateDashboard() {
    document.getElementById('totalLabourers').innerText = labourers.length;
    document.getElementById('totalEmployees').innerText = employees.length;
    document.getElementById('totalJobs').innerText = jobs.length;
}

/* ---- LABOURERS ---- */
function loadLabourers() {
    const list = document.getElementById('labourList');
    list.innerHTML = "";
    labourers.forEach((l, i) => {
        list.innerHTML += `
        <tr>
            <td>${l.name}</td>
            <td>${l.skill}</td>
            <td><span class="status ${l.status.toLowerCase()}">${l.status}</span></td>
            <td>
                <button class="btn btn-success" onclick="verifyLabourer(${i})">Verify</button>
                <button class="btn btn-danger"  onclick="blockLabourer(${i})">Block</button>
            </td>
        </tr>`;
    });
}

function verifyLabourer(index) {
    if (confirm("Verify this labourer?")) { labourers[index].status = "Verified"; loadLabourers(); updateDashboard(); }
}

function blockLabourer(index) {
    if (confirm("Block this labourer?")) { labourers[index].status = "Blocked"; loadLabourers(); }
}

/* ---- EMPLOYEES ---- */
function loadEmployees() {
    const list = document.getElementById('employeeList');
    list.innerHTML = "";
    employees.forEach((e, index) => {
        list.innerHTML += `
        <tr>
            <td>${e.name}</td>
            <td>${e.company}</td>
            <td><span class="status ${e.status.toLowerCase()}">${e.status}</span></td>
            <td class="action-group">
                ${e.status !== "Active"
                    ? `<button class="btn btn-success" onclick="activateEmployee(${index})">Activate</button>`
                    : `<button class="btn btn-danger"  onclick="suspendEmployee(${index})">Suspend</button>`
                }
            </td>
        </tr>`;
    });
}

function suspendEmployee(index) {
    const reason = prompt("Enter suspension reason:");
    if (reason) { employees[index].status = "Suspended"; alert("Employee suspended for: " + reason); loadEmployees(); }
}

function activateEmployee(index) {
    if (confirm("Activate this employee?")) { employees[index].status = "Active"; loadEmployees(); }
}

/* ---- JOBS ---- */
function loadJobs() {
    const list = document.getElementById('jobList');
    list.innerHTML = "";
    jobs.forEach((j, i) => {
        list.innerHTML += `
        <tr>
            <td>${j.job}</td>
            <td>${j.employer}</td>
            <td><span class="status pending">${j.status}</span></td>
            <td>
                <button class="btn btn-success" onclick="approveJob(${i})">Approve</button>
                <button class="btn btn-danger"  onclick="rejectJob(${i})">Reject</button>
            </td>
        </tr>`;
    });
}

function approveJob(i) { jobs[i].status = "Approved"; loadJobs(); }

function rejectJob(i) { jobs.splice(i, 1); loadJobs(); updateDashboard(); }

/* ---- REPORTS ---- */
function loadReports() {
    const list = document.getElementById('reportList');
    list.innerHTML = "";
    reports.forEach((r, index) => {
        list.innerHTML += `
        <tr>
            <td>${r.by}</td>
            <td>${r.against}</td>
            <td>${r.category}</td>
            <td><span class="status priority-${r.priority.toLowerCase()}">${r.priority}</span></td>
            <td><span class="status ${r.status === "Resolved" ? "verified" : "pending"}">${r.status}</span></td>
            <td class="action-group">
                ${r.status === "Open" ? `
                    <button class="btn btn-success" onclick="resolveReport(${index})">Resolve</button>
                    <button class="btn btn-danger"  onclick="dismissReport(${index})">Dismiss</button>
                ` : "—"}
            </td>
        </tr>`;
    });
}

function resolveReport(index) {
    if (confirm("Mark as resolved?")) { reports[index].status = "Resolved"; loadReports(); }
}

function dismissReport(index) {
    if (confirm("Dismiss this report?")) { reports.splice(index, 1); loadReports(); }
}

/* ---- ACCESS USER BY ID (single definition — duplicate removed) ---- */
function fetchUserById() {
    const type      = document.getElementById("userType").value;
    const userId    = document.getElementById("userIdInput").value.trim();
    const container = document.getElementById("userDetails");
    const list      = type === "labourer" ? labourers : employees;
    const user      = list.find(u => u.id === userId);

    if (!user) {
        container.innerHTML = `<p style="color:red;">User not found. Try LAB101, LAB102, EMP201, EMP202</p>`;
        return;
    }

    container.innerHTML = `
        <div class="user-card">
            <h3>${user.name}</h3>
            <p><strong>ID:</strong> ${user.id}</p>
            <p><strong>Role:</strong> ${type}</p>
            <p><strong>Status:</strong>
                <span class="status ${user.status.toLowerCase()}">${user.status}</span>
            </p>
            <div class="action-group">
                ${user.status !== "Active"
                    ? `<button class="btn btn-success" onclick="activateAccount('${type}','${user.id}')">Activate</button>`
                    : `<button class="btn btn-danger"  onclick="suspendAccount('${type}','${user.id}')">Suspend</button>`
                }
                <button class="btn btn-danger" onclick="dismissAccount('${type}','${user.id}')">Dismiss</button>
            </div>
        </div>`;
}

function suspendAccount(type, id) {
    const reason = prompt("Enter suspension reason:");
    if (!reason) return;
    const user = (type === "labourer" ? labourers : employees).find(u => u.id === id);
    user.status = "Suspended";
    alert(`${type} suspended.\nReason: ${reason}`);
    fetchUserById();
}

function activateAccount(type, id) {
    const user = (type === "labourer" ? labourers : employees).find(u => u.id === id);
    user.status = "Active";
    alert("Account activated successfully");
    fetchUserById();
}

function dismissAccount(type, id) {
    if (!confirm("This will permanently remove the account. Continue?")) return;
    const list  = type === "labourer" ? labourers : employees;
    const index = list.findIndex(u => u.id === id);
    list.splice(index, 1);
    document.getElementById("userDetails").innerHTML = "";
    updateDashboard();
    alert("Account dismissed permanently");
}

/* ---- INIT ---- */
updateDashboard();
loadLabourers();
loadEmployees();
loadJobs();
loadReports();