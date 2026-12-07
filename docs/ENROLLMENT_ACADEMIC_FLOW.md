# Enrollment Phase 3: academic load, scheduling and finalization

Phase 3 turns an approved Enrollment application into the portal's existing
academic `enrollments` and `enrollment_subjects` records. It does not create a
second User, Student, Course, Curriculum, Subject, or Admission identity.

## Reused academic ownership

- `subjects` owns Curriculum, semester, year level, units, lecture/laboratory
  hours, active state, and the existing single prerequisite.
- `sections` owns Course, academic year, semester, year level, capacity, state,
  and optional adviser.
- `section_subjects` owns one teaching assignment per Section and Subject,
  including its Professor. `section_subject_meetings` stores its weekly days,
  times, and rooms.
- `enrollments` remains the final Student + term + Section academic record.
- `enrollment_subjects` remains the final enrolled-subject and Professor link.

The additive Enrollment migrations add optimistic versions and conflict indexes
to Sections/schedules, draft load storage, an application Section/final
Enrollment link, staff load-review/finalization timestamps, weekly meetings,
schedule-publication snapshots, subject petitions, and Laravel's standard
database notifications table. They do not replace existing academic tables.

## Subject-load rules

Regular applications receive the complete active subject set for the Student's
existing Curriculum, semester, and year level. The server generates this set;
the Student cannot substitute subject IDs. An empty standard load is rejected.

Irregular applications may select active subjects from that same Curriculum and
semester. The server rejects empty/duplicate IDs, subjects outside the
Curriculum, already completed subjects, and a subject whose existing prerequisite
has no recorded passing completion. A passing completion means an existing
enrolled/completed academic Enrollment whose EnrollmentSubject is completed with
`Passed`. Units are summed from persisted Subjects. Student edits clear prior
staff review; staff must review the final selection.

Transferee and Returnee loads use the same validated Curriculum boundary and are
staff prepared. The current schema has no approved transfer-credit equivalence or
course-substitution model, so the system does not fabricate one. Staff may use
only the existing academic history and Curriculum subjects until such policy and
data are explicitly designed.

## Section reservation and capacity

Only Admin and Registrar Staff can assign a Section. It must be open and match
the application's Course, year level, academic year, and semester. Approved
applications with a Section and no linked final Enrollment count as reservations;
pending/enrolled academic records count as occupied seats. Assignment and
finalization lock the active academic-year parent row, application, and Section,
then recount seats. This serializes concurrent reservations even when the Section
initially has no reservations. Cancelled/rejected applications cease counting
because only approved applications reserve seats. A failed transaction restores
the previous reservation and creates no partial final record.

Section edits use a version. A referenced Section cannot change its term, or its
Course/year level after use, and capacity cannot fall below occupied plus reserved
seats. There is no destructive Section-delete endpoint.

## Scheduling and conflicts

Admin and Registrar Staff share Section and schedule management. A schedule must
use an active subject belonging to an active Curriculum for the Section Course,
year level, and semester, plus an active Professor account. The unique Section
+ Subject rule means one teaching assignment per subject in a Section; that
assignment may have multiple weekly meetings on different days. An existing
subject assignment without meeting details is a pending schedule that staff can
complete rather than recreate.

For meetings on the same day and academic term, an overlap exists when:

```text
new_start < existing_end AND new_end > existing_start
```

An overlap is rejected when the Section, Professor, or normalized room matches.
Different days and exactly adjacent meetings are allowed. Start must precede end.
Every writer locks the academic-year parent before checking existing meetings,
which protects the empty-set concurrent-insert case. Versions reject stale edits.
A schedule referenced by a final Enrollment cannot be deleted or moved to a new
Section/Subject. For an already published schedule, a new Professor is staged in
`pending_professor_id`; the current Professor retains class, roster, and grading
access until publication atomically transfers the assignment, EnrollmentSubject
Professor, and draft/returned grade sheet.
Saving meeting times and rooms changes the staff draft only. Staff must
separately publish it before students see those details. Editing a published
schedule keeps its previous published times and room visible to students until
the new draft is published. Publication rechecks conflicts and requires an
explicit confirmation. A schedule that has never been published still assigns
its Professor on save, as there is no released teaching assignment to preserve.

## Atomic finalization

Only Admin or Registrar Staff can explicitly finalize an approved application.
Inside one retryable transaction the service locks/revalidates the actor, owned
User, Student, active year/semester, application, Section, current capacity,
subject load, teaching assignments, and active Professors. It rechecks academic readiness,
the application's Course/Curriculum/year snapshot, staff review, prerequisites,
and the existing unique Student + term guard.

The service then creates one existing `enrollments` row with status `enrolled`,
creates one `enrollment_subjects` row per validated Subject, links the application
to the final record, changes the application to `enrolled`, timestamps it, writes
the allowlisted audit event, and writes the Student notification. Any exception,
including audit failure, rolls all of this back. Repeating finalization for the
already linked application returns the same result without another academic row,
subject row, event, or notification. Database unique keys remain the last guard.
Finalization can precede completion and publication of meeting details; the
student sees a pending schedule until staff publishes it.

## Subject petitions

During an open Enrollment period, a Student with a verified Course and
Curriculum can request either:

- **Open a subject:** an active Curriculum subject with no Section assignment
  in that Course and term; or
- **Retake a failed subject:** an active Curriculum subject with a failed result
  from a prior term, recorded in a completed CDM Enrollment subject or a
  Registrar-verified historical grade. A later passing result or an existing
  enrollment in the subject for the petition term makes it ineligible. If a
  Section is already assigned to that subject for the petition term, the
  Student should use the normal enrollment path instead of creating a new
  retake petition. A closed Section still needs Registrar follow-up.

The Student's Subjects page lists verified failed back subjects separately
from petition history. Each row shows its curriculum year, units, and whether
the subject is already enrolled, has a Section this term, has a petition, or
can be requested. This status is informational: it does not reserve a seat or
approve an academic load. A verified failed back subject uses the retake path,
not the general open-subject path.

Only one petition per Student, subject, and period is allowed, regardless of
request type. The failure source is recorded with a retake petition, and
eligibility is checked again before endorsement so corrected grades cannot
silently support stale requests. Admin and Registrar Staff can endorse or
decline a pending petition and add a review note; the Student is notified.
Endorsement does **not** approve an academic load, create a Section or teaching
assignment, publish a schedule, reserve a seat, or enroll the Student. Staff
use Enrollment → Petitions → Back subjects to group retake requests by subject,
program, curriculum, and term. From that workbench they can create or select a
Section, assign a Professor and meeting, publish the schedule, and review the
students petitioning for that offering. An endorsed back subject may be offered
in the current term even when the curriculum lists it under another semester.

For an approved application that is not yet finalized, the workbench opens the
existing academic-enrollment review; staff finalize the normal load first. For
an already enrolled student, a separate registrar-reviewed add/drop amendment
requires a reason and explicit confirmation. Adding checks the recorded failure,
published offering, program/curriculum/term, seat capacity, timetable, and
grade-sheet state before updating the class and professor roster. Dropping is
limited to a back subject added through that petition and is blocked once
scores or grade submissions exist. Both actions keep an append-only amendment
record, Enrollment audit event, and Student notification. No student is added
automatically merely because a petition was endorsed.

Registrar Staff and Admin review petitions on Enrollment → Petitions. The queue
defaults to pending requests and supports server-side search by student number,
student name, subject code/name, and program code, plus request type, program,
academic term, status, and age sorting. Scheduling has a collapsed finder for
student/subject, status, and type; matching requests open in the dedicated
Petitions page for review rather than duplicating the queue.

## Access and views

Students can read only their own applications, loads, petitions, academic records, schedule,
COR, and Enrollment notifications. The COR exists only for finalized enrolled or
completed records and uses the actual Student number, Course, term, Section,
Subjects, units, hours, and published Section schedule. It includes no invented
fees, payment status, signatures, or authority claims.

Professors can read only Sections they advise or teach, published meeting details,
and enrolled rosters for those Sections. They cannot manage periods,
applications, Sections, schedules, loads, approval, or finalization. Admin and
Registrar Staff have equal Enrollment staff access. Guest, inactive, suspended,
and unrelated Student/Professor identities fail closed.

Lists are paginated. Records support Student name/number, Course, Section, term,
classification, and status filters plus stable sorting. Relations used by rows
are eager loaded, option lists are bounded, and the migration indexes the term /
state and overlap fields used by capacity and conflict queries.

## Notifications and audit

Phase 3 uses the User model's existing Laravel `Notifiable` support and the
framework database notification channel. It sends load ready/updated, Section
assigned, final enrollment, workflow rejection, and finalized-Section schedule
publication and petition-review notices where those events occur. It does not use Monitoring's risk
notifications and does not add another notification service.

Allowlisted Enrollment audit actions cover subject preparation/update, Section
assignment, finalization, Section creation/update, and schedule
creation/update/deletion/publication. Audit and the associated mutation share a transaction.

## Remaining limits

- The schema supports one prerequisite per Subject and one teaching assignment
  per Section/Subject. It supports multiple weekly meetings on different days,
  but not multiple meetings for the same assignment on one day; compound
  prerequisites or same-day lecture/laboratory patterns require an approved
  academic model change.
- There is no transfer-credit equivalence or substitution table, so Transferee
  automation is intentionally limited to recorded history and staff review.
- The COR is a live academic view rather than an immutable issued-document
  snapshot. Published schedule changes appear in the current COR/schedule; a
  saved draft does not appear until published.
- Published schedules saved with a different Professor before the staged-handoff
  change may already have transferred access while retaining an older published
  snapshot. The new migration does not silently reverse those historical
  transfers; staff should review and publish those outstanding changes.
- No fee schedule, assessment, payment, signature, or official issuance policy
  exists in the current data model, so none is displayed or inferred.
