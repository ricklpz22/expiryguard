"""ExpiryGuard - minimal Flask front end. All data access goes through database functions/procedures."""
import os
from contextlib import closing
from datetime import date, timedelta
from functools import wraps

import psycopg2
import psycopg2.extras
from flask import Flask, flash, g, redirect, render_template, request, session

app = Flask(__name__)
app.secret_key = os.getenv("SECRET_KEY", "change-me")

# username -> (app_users.user_id, PostgreSQL login role). Password = that role's DB password (demo-grade auth).
USERS = {"owner01": (1, "app_owner"), "staff01": (2, "app_staff"), "staff02": (3, "app_staff"),
         "manager01": (4, "app_manager")}
DB_PASSWORDS = {"app_owner": os.getenv("OWNER_DB_PASSWORD", "Owner#2026"),
                "app_staff": os.getenv("STAFF_DB_PASSWORD", "Staff#2026"),
                "app_manager": os.getenv("MANAGER_DB_PASSWORD", "Manager#2026")}
SECTIONS = ["dashboard", "products", "batches", "transactions", "reports"]
PAGE_SIZE = 25
# DB_HOSTS / DB_PORTS accept lists for failover, e.g. "localhost,localhost" and "5433,5434"
DB = dict(host=os.getenv("DB_HOSTS", "localhost"), port=os.getenv("DB_PORTS", "5432"),
          dbname=os.getenv("DB_NAME", "expiryguard_db"), target_session_attrs="read-write")


def db(sql, args=()):
    """Run one statement as the logged-in user's database role and return rows as dicts."""
    role = session["db_user"]
    with closing(psycopg2.connect(user=role, password=DB_PASSWORDS[role], **DB)) as conn, conn, \
            conn.cursor(cursor_factory=psycopg2.extras.RealDictCursor) as cur:
        cur.execute(sql, args)
        return cur.fetchall() if cur.description else []


def act(sql, args, done):
    """Call a stored procedure; flash success or the database's own error message."""
    try:
        db(sql, args)
        flash(done)
    except psycopg2.Error as e:
        flash(e.diag.message_primary or str(e), "error")


def my_sections():
    """Sections the current role may open. The manager's list comes live from the database."""
    if "sections" not in g:
        role = session.get("db_user")
        if role in ("app_owner", "app_staff"):
            g.sections = SECTIONS
        elif role == "app_manager":
            g.sections = [r["section"] for r in db("SELECT * FROM expiryguard.fn_my_sections()")]
        else:
            g.sections = []
    return g.sections


def access(section=None, owner=False):
    """Require login; optionally an owner, or a section the manager has been granted."""
    def decorator(f):
        @wraps(f)
        def wrapper(*args, **kwargs):
            if "uid" not in session:
                return redirect("/login")
            if (owner and session["db_user"] != "app_owner") or (section and section not in my_sections()):
                flash("You do not have access to this page. Ask the owner.", "error")
                return render_template("base.html"), 403
            return f(*args, **kwargs)
        return wrapper
    return decorator


@app.context_processor
def inject_role():
    role = session.get("db_user")
    return {"is_owner": role == "app_owner", "can_edit": role in ("app_owner", "app_staff"),
            "allowed": my_sections()}


@app.route("/login", methods=["GET", "POST"])
def login():
    if request.method == "POST":
        user = USERS.get(request.form["username"])
        if user and request.form["password"] == DB_PASSWORDS[user[1]]:
            session.update(uid=user[0], db_user=user[1], username=request.form["username"])
            return redirect("/")
        flash("Invalid username or password", "error")
    return render_template("login.html")


@app.route("/logout")
def logout():
    session.clear()
    return redirect("/login")


@app.route("/")
@access("dashboard")
def dashboard():
    return render_template("dashboard.html",
                           s=db("SELECT * FROM expiryguard.fn_dashboard_summary()")[0],
                           alerts=db("SELECT * FROM expiryguard.fn_alerts(true, 20)"))


@app.post("/alerts/<int:alert_id>/ack")
@access()
def ack_alert(alert_id):
    act("CALL expiryguard.sp_acknowledge_alert(%s, %s)", (alert_id, session["uid"]), "Alert acknowledged")
    return redirect("/")


@app.post("/refresh")
@access()
def refresh():
    act("CALL expiryguard.sp_refresh_risk()", (), "Risk scores refreshed")
    return redirect("/")


@app.route("/products")
@access("products")
def products():
    q, edit, item = request.args.get("q", ""), request.args.get("edit", type=int), None
    if edit and session["db_user"] == "app_owner":
        item = next(iter(db("SELECT * FROM expiryguard.fn_get_product(%s)", (edit,))), None)
    return render_template("products.html", q=q, item=item,
                           rows=db("SELECT * FROM expiryguard.fn_search_products(%s)", (q or None,)),
                           cats=db("SELECT * FROM expiryguard.fn_categories()"))


@app.post("/products/save")
@access()
def save_product():
    f, uid = request.form, session["uid"]
    common = (f["name"], f["category_id"], f["cost"], f["price"], f["reorder"])
    if f.get("id"):
        act("CALL expiryguard.sp_update_product(%s,%s,%s,%s,%s,%s,%s,%s)",
            (f["id"], *common, "active" in f, uid), "Product updated")
    else:
        act("CALL expiryguard.sp_add_product(%s,%s,%s,%s,%s,%s,%s,NULL)", (f["sku"], *common, uid), "Product added")
    return redirect("/products")


@app.post("/products/<int:product_id>/delete")
@access()
def delete_product(product_id):
    act("CALL expiryguard.sp_delete_product(%s, %s)", (product_id, session["uid"]), "Product deleted")
    return redirect("/products")


@app.route("/batches")
@access("batches")
def batches():
    days = request.args.get("days", type=int)
    return render_template("batches.html", days=days,
                           rows=db("SELECT * FROM expiryguard.fn_fefo_list(NULL, %s, 100)", (days,)),
                           products=db("SELECT product_id, product_name FROM expiryguard.fn_search_products()"))


@app.post("/batches/receive")
@access()
def receive_batch():
    f = request.form
    act("CALL expiryguard.sp_receive_batch(%s,%s,%s,%s,NULL)",
        (f["product_id"], f["qty"], f["expiry"], session["uid"]), "Batch received")
    return redirect("/batches")


@app.post("/batches/<int:batch_id>/out")
@access()
def stock_out(batch_id):
    f = request.form
    act("CALL expiryguard.sp_record_stock_out(%s,%s,%s,%s)",
        (batch_id, f["type"], f["qty"], session["uid"]), "Stock updated")
    return redirect("/batches")


@app.post("/batches/<int:batch_id>/delete")
@access()
def delete_batch(batch_id):
    act("CALL expiryguard.sp_delete_batch(%s, %s)", (batch_id, session["uid"]), "Batch deleted")
    return redirect("/batches")


@app.route("/transactions")
@access("transactions")
def transactions():
    pid, ttype = request.args.get("product", type=int), request.args.get("type") or None
    page = max(request.args.get("page", 1, type=int), 1)
    total = db("SELECT expiryguard.fn_transaction_count(%s, %s) AS n", (pid, ttype))[0]["n"]
    return render_template("transactions.html", page=page, total=total, pid=pid, ttype=ttype or "",
                           pages=max(-(-total // PAGE_SIZE), 1),
                           rows=db("SELECT * FROM expiryguard.fn_transactions(%s, %s, %s, %s)",
                                   (pid, ttype, PAGE_SIZE, (page - 1) * PAGE_SIZE)),
                           products=db("SELECT product_id, product_name FROM expiryguard.fn_search_products()"))


@app.route("/report")
@access("reports")
def report():
    start = request.args.get("start") or str(date.today() - timedelta(days=30))
    end = request.args.get("end") or str(date.today())
    return render_template("report.html", start=start, end=end,
                           waste=db("SELECT * FROM expiryguard.fn_waste_report(%s, %s) LIMIT 20", (start, end)),
                           frequent=db("SELECT * FROM expiryguard.fn_frequently_at_risk(10)"))


@app.route("/permissions")
@access(owner=True)
def permissions():
    return render_template("permissions.html", rows=db("SELECT * FROM expiryguard.fn_manager_permissions()"))


@app.post("/permissions/<section>/<action>")
@access(owner=True)
def change_permission(section, action):
    procedure = {"grant": "sp_grant_access", "revoke": "sp_revoke_access"}.get(action)
    if procedure:
        act(f"CALL expiryguard.{procedure}(%s, %s)", (section, session["uid"]), f"Access to '{section}': {action} done")
    return redirect("/permissions")


@app.route("/audit")
@access(owner=True)
def audit():
    return render_template("audit.html", rows=db("SELECT * FROM expiryguard.fn_access_audit(100)"))


if __name__ == "__main__":
    app.run(debug=True)
