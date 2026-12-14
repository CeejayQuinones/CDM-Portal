export const STUDENT_DOCUMENT_REQUEST_TOUR_EVENT = 'cdm:student-document-request-tour'

export const documentRequestGuideInstructions = [
  'Select Request a Document to open the request form. Search the available document types and tick every document you need.',
  'Read each document’s processing time, appointment requirement, and displayed price. A document’s first request of the day is free; repeat requests may have a fee.',
  'Choose a shared purpose. If you select Others, describe your reason. You can set a different purpose for an individual document in the review section.',
  'Review the selected documents, choose 1–10 copies of each, and check the estimated total. Submit becomes available when the required information is complete.',
  'After submitting, open My Requests to follow each document’s status. Use View to read Registrar remarks, appointment details, and available next actions.',
]

export const documentRequestGuideSteps = [
  {
    selector: '.request-composer-header',
    title: 'Start a document request',
    description: 'This is the request form. The tour will show you what to complete; it will not send a request.',
    details: ['You can close this form without submitting if you are not ready.'],
  },
  {
    selector: '.request-composer-progress',
    title: 'Follow the three stages',
    description: 'Choose documents, set your purpose, then review everything before you submit.',
  },
  {
    selector: '.request-catalog',
    title: 'Find and select documents',
    description: 'Search by name or description, then tick one or more available document types.',
    details: ['Check each item’s processing days and whether a Registrar appointment is required.'],
  },
  {
    selector: '.request-catalog-note',
    title: 'Check the price',
    description: 'The form shows whether this document’s first request today is free or a regular fee applies.',
    details: ['Repeat requests for the same document on the same day use the regular fee. The review shows your estimated total.'],
  },
  {
    selector: '.request-purpose-panel',
    title: 'Tell the Registrar why',
    description: 'Select a shared purpose for the documents in this request.',
    details: ['If you choose Others, enter the specific reason in the text box that appears.'],
  },
  {
    selector: '.student-request-cart',
    title: 'Review each document',
    description: 'Selected documents appear here. Set the number of copies for each one, from 1 to 10.',
    details: ['You may remove an item or choose a different purpose for one document. If that purpose is Others, add an explanation.'],
  },
  {
    selector: '.request-composer-footer',
    title: 'Check and submit',
    description: 'Review the estimated total and press Submit Requests only when your selections and purposes are correct.',
    details: ['The submit button stays unavailable until required information is complete. This tour does not press it for you.'],
  },
  {
    selector: null,
    title: 'Track what happens next',
    description: 'After you submit, each document appears in My Requests with its own status, even when you submitted several together.',
    details: ['Use View to read status history, Registrar remarks, appointment details if required, and any available next action.', 'After the tour, complete the form or close it to return to My Requests.'],
  },
]
