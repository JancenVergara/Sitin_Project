/* ================================================
   CCS Sit-in Monitoring System - Main Stylesheet
   ================================================ */

/* ---------- Global ---------- */
body {
    font-family: Arial, sans-serif;
    margin: 0;
    padding: 0;
    background: #000;
}

/* ---------- Video Background ---------- */
#bgVideo {
    position: fixed;
    top: 0;
    left: 0;
    width: 100vw;
    height: 100vh;
    object-fit: cover;
    z-index: 0;
}

/* ---------- Navbar ---------- */
.navbar {
    background: linear-gradient(to right, #0d1b4b, #1a3a6b, #1e6fbd);
    position: relative;
    z-index: 1050;
}

.navbar .dropdown-menu {
    z-index: 1051;
}

.navbar-brand,
.nav-link {
    color: #fff !important;
    font-weight: 500;
}

.nav-link:hover {
    color: #d0d8e8 !important;
}

.navbar-logo {
    padding-right: 10px;
}

.navbar-logo img {
    height: 32px;
    width: auto;
}

/* ---------- Login Page ---------- */
.login-wrapper {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    min-height: calc(100vh - 56px);
    padding: 30px 16px;
    position: relative;
    z-index: 2;
}

.logo-container {
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 24px;
}

.logo-container img {
    max-width: 360px;
    width: 100%;
}

.login-card {
    background: rgba(255, 255, 255, 0.93);
    border-radius: 8px;
    padding: 40px 50px;
    box-shadow: 0 8px 32px rgba(0, 0, 0, 0.35);
    width: 100%;
    max-width: 600px;
    backdrop-filter: blur(6px);
}

/* ---------- Register Page ---------- */
.register-wrapper {
    background: rgba(255, 255, 255, 0.93);
    max-width: 870px;
    margin: 40px auto;
    border-radius: 8px;
    padding: 40px 50px;
    box-shadow: 0 8px 32px rgba(0, 0, 0, 0.35);
    position: relative;
    z-index: 2;
    backdrop-filter: blur(6px);
}

.btn-back {
    background-color: #dc3545;
    color: #fff;
    border: none;
    border-radius: 4px;
    padding: 5px 16px;
    font-size: 14px;
    position: absolute;
    top: 15px;
    left: 15px;
    text-decoration: none;
}

.btn-back:hover {
    background-color: #b02a37;
    color: #fff;
}

h2.signup-title {
    text-align: center;
    font-size: 26px;
    font-weight: 700;
    margin-bottom: 25px;
}

.illustration {
    display: flex;
    align-items: center;
    justify-content: center;
}

.illustration img {
    max-width: 220px;
}

/* ---------- Dashboard & Edit Profile ---------- */
body.dashboard-page {
    background-color: #f0f2f5;
}

.dashboard-card {
    background: #fff;
    border-radius: 10px;
    padding: 40px;
    box-shadow: 0 2px 12px rgba(0,0,0,0.08);
}

.edit-profile-card {
    background: #fff;
    border-radius: 10px;
    padding: 40px;
    box-shadow: 0 2px 12px rgba(0,0,0,0.08);
}

.section-heading {
    font-weight: 700;
    color: #1a3a6b;
    border-bottom: 2px solid #e9ecef;
    padding-bottom: 6px;
    margin-bottom: 16px;
}

/* ---------- Shared Form Styles ---------- */
.form-control,
select.form-control {
    border-radius: 4px;
    border: 1px solid #ced4da;
    padding: 10px 14px;
    font-size: 14px;
    height: 44px;
    width: 100%;
    background-color: #fff;
    appearance: auto;
}

.form-control::placeholder {
    color: #adb5bd;
}

.form-control:disabled {
    background-color: #e9ecef;
    cursor: not-allowed;
}

.form-label {
    font-size: 13px;
    color: #555;
    margin-bottom: 4px;
    font-weight: 500;
}

.form-group {
    margin-bottom: 14px;
}

/* ---------- Buttons ---------- */
.btn-login {
    background: linear-gradient(to right, #6a0dad, #f5c518);
    color: #fff;
    border: none;
    border-radius: 4px;
    padding: 10px 40px;
    font-size: 16px;
    font-weight: 600;
    width: 100%;
    margin-top: 10px;
}

.btn-login:hover {
    background: linear-gradient(to right, #550a9e, #e0b010);
    color: #fff;
}

.btn-see-profile {
    background: transparent;
    color: #6a0dad;
    border: 2px solid #6a0dad;
    border-radius: 4px;
    padding: 10px 40px;
    font-size: 15px;
    font-weight: 600;
    width: 100%;
    display: block;
    text-align: center;
    text-decoration: none;
    transition: background 0.2s, color 0.2s;
}

.btn-see-profile:hover {
    background: #6a0dad;
    color: #fff;
}

.btn-register {
    background: linear-gradient(to right, #6a0dad, #f5c518);
    color: #fff;
    border: none;
    border-radius: 4px;
    padding: 9px 30px;
    font-size: 15px;
    font-weight: 600;
}

.btn-register:hover {
    background: linear-gradient(to right, #550a9e, #e0b010);
    color: #fff;
}

.btn-save {
    background: linear-gradient(to right, #6a0dad, #f5c518);
    color: #fff;
    border: none;
    border-radius: 4px;
    padding: 10px 36px;
    font-size: 15px;
    font-weight: 600;
}

.btn-save:hover {
    background: linear-gradient(to right, #550a9e, #e0b010);
    color: #fff;
}

.btn-edit-profile {
    background: linear-gradient(to right, #6a0dad, #f5c518);
    color: #fff;
    border: none;
    border-radius: 4px;
    padding: 9px 24px;
    font-size: 14px;
    font-weight: 600;
    text-decoration: none;
    display: inline-block;
}

.btn-edit-profile:hover {
    background: linear-gradient(to right, #550a9e, #e0b010);
    color: #fff;
}

/* ---------- Misc ---------- */
.forgot-password {
    color: #555;
    font-size: 14px;
    text-decoration: none;
}

.forgot-password:hover {
    text-decoration: underline;
    color: #333;
}

.register-link {
    color: #dc3545;
    font-weight: bold;
    text-decoration: none;
}

.register-link:hover {
    text-decoration: underline;
}